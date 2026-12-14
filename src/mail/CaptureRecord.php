<?php

declare(strict_types=1);

namespace ledgehq\craftledge\mail;

use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\MailboxHeader;
use Symfony\Component\Mime\Header\MailboxListHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * Turns a message handed to the capture transport into the bounded JSON
 * record the Ledge runner uploads. Addresses, including Bcc and the envelope
 * recipients, come from the message object and its envelope, never from the
 * serialized message. Header text is stored as UTF-8, with any RFC 2047
 * encoded-words decoded. Attachment bytes are never read: an attachment is
 * listed by name, type and, when known without reading it, size.
 */
final class CaptureRecord
{
    public const VERSION = 1;

    public const MAX_SUBJECT_BYTES = 1024;
    public const MAX_ADDRESSES = 100;
    public const MAX_ADDRESS_BYTES = 320;
    public const MAX_NAME_BYTES = 256;
    public const MAX_HEADERS = 20;
    public const MAX_HEADER_BYTES = 1024;
    public const MAX_ATTACHMENTS = 50;
    public const MAX_HTML_BYTES = 524288;
    public const MAX_TEXT_BYTES = 262144;
    public const MAX_URI_BYTES = 2048;

    /** Ledge accepts 1 MB per message; the encoded record stays under this. */
    public const MAX_ENCODED_BYTES = 921600;

    public const BODY_UNAVAILABLE_SIGNED_OR_ENCRYPTED = 'signed or encrypted';

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    private const ADDRESS_FIELDS = [
        'from' => 'From',
        'to' => 'To',
        'cc' => 'Cc',
        'bcc' => 'Bcc',
        'reply_to' => 'Reply-To',
    ];

    /** Headers kept besides the address and subject fields; any `X-*` header is kept too. */
    private const SELECTED_HEADERS = [
        'date', 'message-id', 'in-reply-to', 'references', 'sender', 'return-path',
        'list-id', 'list-unsubscribe', 'list-unsubscribe-post', 'precedence',
        'auto-submitted', 'priority', 'importance',
    ];

    /**
     * @param array{context: string, request_uri: string|null} $context
     * @return array<string, mixed>
     */
    public static function build(
        RawMessage $message,
        ?Envelope $envelope,
        string $id,
        float $capturedAt,
        array $context,
        ?string $messageId = null,
    ): array {
        $omitted = [];
        $headers = $message instanceof Message ? $message->getHeaders() : new Headers();

        $record = [
            'version' => self::VERSION,
            'id' => $id,
            'captured_at' => self::timestamp($capturedAt),
            'context' => $context['context'],
            'request_uri' => self::cut($context['request_uri'], self::MAX_URI_BYTES),
            'message_id' => self::cut($messageId, self::MAX_HEADER_BYTES),
            'subject' => self::cut(self::headerText($headers, 'Subject'), self::MAX_SUBJECT_BYTES),
        ];

        foreach (self::ADDRESS_FIELDS as $field => $headerName) {
            $record[$field] = self::addressList(self::headerAddresses($headers, $headerName), $field, $omitted);
        }

        $record['envelope'] = self::envelope($envelope, $omitted);
        $record['headers'] = self::selectedHeaders($headers, $omitted);
        $record['html'] = null;
        $record['text'] = null;
        $record['truncated'] = false;
        $record['attachments'] = [];
        $record['body_unavailable'] = null;

        if ($message instanceof Email) {
            [$record['html'], $htmlCut] = self::body($message->getHtmlBody(), $message->getHtmlCharset(), self::MAX_HTML_BYTES);
            [$record['text'], $textCut] = self::body($message->getTextBody(), $message->getTextCharset(), self::MAX_TEXT_BYTES);
            $record['truncated'] = $htmlCut || $textCut;
            $record['attachments'] = self::attachments($message, $omitted);
        } else {
            $record['body_unavailable'] = self::BODY_UNAVAILABLE_SIGNED_OR_ENCRYPTED;
        }

        $record['omitted'] = (object)$omitted;

        return $record;
    }

    /**
     * Encodes the record and makes sure the result fits
     * MAX_ENCODED_BYTES: escaping can grow a body well past its raw size, so
     * the encoded length is what is checked. The HTML body is cut first,
     * then the text body, then headers and long address lists.
     *
     * @param array<string, mixed> $record
     * @throws RuntimeException when even the reduced record does not fit
     */
    public static function encode(array $record, int $maxBytes = self::MAX_ENCODED_BYTES): string
    {
        $json = json_encode($record, self::JSON_FLAGS);
        $reduced = false;

        while (strlen($json) > $maxBytes) {
            $excess = strlen($json) - $maxBytes;

            if (is_string($record['html'] ?? null) && $record['html'] !== '') {
                $record['html'] = self::shrink($record['html'], $excess);
            } elseif (is_string($record['text'] ?? null) && $record['text'] !== '') {
                $record['text'] = self::shrink($record['text'], $excess);
            } elseif (!$reduced) {
                $record = self::reduce($record);
                $reduced = true;
            } else {
                throw new RuntimeException('The captured message does not fit the size limit.');
            }

            $record['truncated'] = true;
            $json = json_encode($record, self::JSON_FLAGS);
        }

        return $json;
    }

    /**
     * Cuts a body so its encoded form loses at least `$excess` bytes, in
     * proportion to how much escaping grew it, so a body of escape-heavy
     * characters keeps the prefix that fits instead of being emptied.
     */
    private static function shrink(string $body, int $excess): string
    {
        $encoded = strlen((string)json_encode($body, self::JSON_FLAGS & ~JSON_THROW_ON_ERROR));
        $target = $encoded - $excess - 64;

        if ($target <= 2 || $encoded <= 0) {
            return '';
        }

        $keep = (int)floor(strlen($body) * ($target / $encoded));

        return (string)self::cut($body, max(0, min($keep, strlen($body) - 1)));
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function reduce(array $record): array
    {
        $omitted = (array)($record['omitted'] ?? []);
        $keep = 10;

        foreach (array_keys(self::ADDRESS_FIELDS) as $field) {
            $list = (array)($record[$field] ?? []);
            if (count($list) > $keep) {
                $omitted[$field] = ($omitted[$field] ?? 0) + count($list) - $keep;
                $record[$field] = array_slice($list, 0, $keep);
            }
        }

        $recipients = (array)($record['envelope']['recipients'] ?? []);
        if (count($recipients) > $keep) {
            $omitted['envelope_recipients'] = ($omitted['envelope_recipients'] ?? 0) + count($recipients) - $keep;
            $record['envelope']['recipients'] = array_slice($recipients, 0, $keep);
        }

        $headerCount = count((array)($record['headers'] ?? []));
        if ($headerCount > 0) {
            $omitted['headers'] = ($omitted['headers'] ?? 0) + $headerCount;
            $record['headers'] = [];
        }

        $attachments = (array)($record['attachments'] ?? []);
        if (count($attachments) > $keep) {
            $omitted['attachments'] = ($omitted['attachments'] ?? 0) + count($attachments) - $keep;
            $record['attachments'] = array_slice($attachments, 0, $keep);
        }

        $record['omitted'] = (object)$omitted;

        return $record;
    }

    private static function timestamp(float $time): string
    {
        $seconds = (int)floor($time);
        $milliseconds = min(999, (int)floor(($time - $seconds) * 1000));

        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $milliseconds);
    }

    private static function headerText(Headers $headers, string $name): ?string
    {
        try {
            $header = $headers->get($name);

            return $header === null ? null : self::headerValue($header);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A header's value as readable UTF-8: an unstructured header (Subject,
     * any `X-*`) gives its raw value, and encoded-words in any other header's
     * text are decoded.
     */
    private static function headerValue(HeaderInterface $header): string
    {
        if ($header instanceof UnstructuredHeader) {
            return $header->getValue();
        }

        return self::decodeWords($header->getBodyAsString());
    }

    private static function decodeWords(string $value): string
    {
        $value = (string)preg_replace('/\r\n(?=[ \t])/', '', $value);

        if (!str_contains($value, '=?')) {
            return $value;
        }

        try {
            if (function_exists('iconv_mime_decode')) {
                $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
                if (is_string($decoded)) {
                    return $decoded;
                }
            }

            if (function_exists('mb_decode_mimeheader')) {
                return mb_decode_mimeheader($value);
            }
        } catch (Throwable) {
        }

        return $value;
    }

    /**
     * @return Address[]
     */
    private static function headerAddresses(Headers $headers, string $name): array
    {
        $header = $headers->get($name);

        if ($header instanceof MailboxListHeader) {
            return $header->getAddresses();
        }

        if ($header instanceof MailboxHeader) {
            return [$header->getAddress()];
        }

        return [];
    }

    /**
     * @param Address[] $addresses
     * @param array<string, int> $omitted
     * @return array<int, array{address: string, name: string}>
     */
    private static function addressList(array $addresses, string $field, array &$omitted): array
    {
        if (count($addresses) > self::MAX_ADDRESSES) {
            $omitted[$field] = count($addresses) - self::MAX_ADDRESSES;
            $addresses = array_slice($addresses, 0, self::MAX_ADDRESSES);
        }

        $list = [];

        foreach ($addresses as $address) {
            $list[] = self::address($address);
        }

        return $list;
    }

    /**
     * @return array{address: string, name: string}
     */
    private static function address(Address $address): array
    {
        return [
            'address' => (string)self::cut($address->getAddress(), self::MAX_ADDRESS_BYTES),
            'name' => (string)self::cut($address->getName(), self::MAX_NAME_BYTES),
        ];
    }

    /**
     * @param array<string, int> $omitted
     * @return array{sender: string|null, recipients: string[]}
     */
    private static function envelope(?Envelope $envelope, array &$omitted): array
    {
        $sender = null;
        $recipients = [];

        if ($envelope === null) {
            return ['sender' => null, 'recipients' => []];
        }

        try {
            $sender = self::cut($envelope->getSender()->getAddress(), self::MAX_ADDRESS_BYTES);
        } catch (Throwable) {
        }

        try {
            $addresses = $envelope->getRecipients();
        } catch (Throwable) {
            $addresses = [];
        }

        if (count($addresses) > self::MAX_ADDRESSES) {
            $omitted['envelope_recipients'] = count($addresses) - self::MAX_ADDRESSES;
            $addresses = array_slice($addresses, 0, self::MAX_ADDRESSES);
        }

        foreach ($addresses as $address) {
            $recipients[] = (string)self::cut($address->getAddress(), self::MAX_ADDRESS_BYTES);
        }

        return ['sender' => $sender, 'recipients' => $recipients];
    }

    /**
     * @param array<string, int> $omitted
     * @return array<int, array{name: string, value: string}>
     */
    private static function selectedHeaders(Headers $headers, array &$omitted): array
    {
        $selected = [];
        $skipped = 0;

        foreach ($headers->all() as $header) {
            $name = $header->getName();
            $lower = strtolower($name);

            if (!in_array($lower, self::SELECTED_HEADERS, true) && !str_starts_with($lower, 'x-')) {
                continue;
            }

            if (count($selected) >= self::MAX_HEADERS) {
                $skipped++;
                continue;
            }

            try {
                $value = self::headerValue($header);
            } catch (Throwable) {
                continue;
            }

            $selected[] = [
                'name' => (string)self::cut($name, 128),
                'value' => (string)self::cut($value, self::MAX_HEADER_BYTES),
            ];
        }

        if ($skipped > 0) {
            $omitted['headers'] = $skipped;
        }

        return $selected;
    }

    /**
     * A stream that can't be rewound isn't read (that would consume it) and
     * counts as cut.
     *
     * @param mixed $body string, stream resource or null
     * @return array{0: string|null, 1: bool} the body and whether it was cut
     */
    private static function body(mixed $body, ?string $charset, int $maxBytes): array
    {
        if (is_resource($body)) {
            $meta = stream_get_meta_data($body);
            if (!$meta['seekable']) {
                return [null, true];
            }
            $body = stream_get_contents($body, $maxBytes + 1, 0);
        }

        if (!is_string($body)) {
            return [null, false];
        }

        if ($charset !== null && strcasecmp($charset, 'utf-8') !== 0 && function_exists('mb_convert_encoding')) {
            try {
                $converted = @mb_convert_encoding($body, 'UTF-8', $charset);
                if (is_string($converted)) {
                    $body = $converted;
                }
            } catch (Throwable) {
            }
        }

        if (strlen($body) <= $maxBytes) {
            return [$body, false];
        }

        return [self::cut($body, $maxBytes), true];
    }

    /**
     * @param array<string, int> $omitted
     * @return array<int, array{filename: string|null, content_type: string, size_bytes: int|null, inline: bool}>
     */
    private static function attachments(Email $email, array &$omitted): array
    {
        try {
            $parts = $email->getAttachments();
        } catch (Throwable) {
            return [];
        }

        if (count($parts) > self::MAX_ATTACHMENTS) {
            $omitted['attachments'] = count($parts) - self::MAX_ATTACHMENTS;
            $parts = array_slice($parts, 0, self::MAX_ATTACHMENTS);
        }

        $list = [];

        foreach ($parts as $part) {
            try {
                $headers = $part->getPreparedHeaders();
                $filename = $headers->getHeaderParameter('Content-Disposition', 'filename')
                    ?? $headers->getHeaderParameter('Content-Type', 'name');
                $disposition = $headers->has('Content-Disposition') ? $headers->getHeaderBody('Content-Disposition') : null;
            } catch (Throwable) {
                $filename = null;
                $disposition = null;
            }

            $list[] = [
                'filename' => self::cut(is_string($filename) ? $filename : null, 255),
                'content_type' => (string)self::cut($part->getMediaType() . '/' . $part->getMediaSubtype(), 255),
                'size_bytes' => self::attachmentSize($part),
                'inline' => is_string($disposition) && strcasecmp($disposition, 'inline') === 0,
            ];
        }

        return $list;
    }

    /**
     * The size without reading the attachment: a file part's size on disk,
     * an in-memory string's length, a regular file stream's size from
     * `fstat()`.
     * Null for anything else (another kind of stream), since `getBody()`
     * would load the whole file or stream.
     */
    private static function attachmentSize(DataPart $part): ?int
    {
        try {
            $property = new ReflectionProperty(TextPart::class, 'body');
            $property->setAccessible(true);
            $body = $property->getValue($part);
        } catch (Throwable) {
            return null;
        }

        if (is_string($body)) {
            return strlen($body);
        }

        if (is_object($body) && method_exists($body, 'getPath')) {
            $path = $body->getPath();
            $size = is_string($path) ? @filesize($path) : false;

            return $size === false ? null : $size;
        }

        if (is_resource($body)) {
            $meta = stream_get_meta_data($body);
            if ($meta['stream_type'] === 'STDIO') {
                $stat = @fstat($body);

                return is_array($stat) && ($stat['mode'] & 0170000) === 0100000 ? (int)$stat['size'] : null;
            }
        }

        return null;
    }

    private static function cut(?string $value, int $maxBytes): ?string
    {
        if ($value === null || strlen($value) <= $maxBytes) {
            return $value;
        }

        return mb_strcut($value, 0, $maxBytes, 'UTF-8');
    }
}
