<?php

namespace Modules\WinmailAttachments;

/**
 * Minimal reader for Outlook TNEF (winmail.dat) files.
 * Returns the files packed inside: name, MIME type, content ID and bytes.
 * Pure PHP, no extensions. Never throws on bad input: returns what it could read.
 */
class Tnef
{
    const SIGNATURE = 0x223E9F78;

    // TNEF attributes (level 2 = attachment).
    const ATT_ATTACH_REND_DATA = 0x00069002; // starts a new attachment
    const ATT_ATTACH_TITLE = 0x00018010;     // short file name
    const ATT_ATTACH_DATA = 0x0006800F;      // file bytes
    const ATT_ATTACHMENT = 0x00069005;       // MAPI properties of the attachment

    // MAPI property IDs.
    const PR_ATTACH_DATA = 0x3701;
    const PR_ATTACH_FILENAME = 0x3704;
    const PR_ATTACH_METHOD = 0x3705;
    const PR_ATTACH_LONG_FILENAME = 0x3707;
    const PR_ATTACH_MIME_TAG = 0x370E;
    const PR_ATTACH_CONTENT_ID = 0x3712;
    const PR_DISPLAY_NAME = 0x3001;

    const ATTACH_EMBEDDED_MSG = 5;
    const MAX_DEPTH = 3;

    public static function isTnef($bin)
    {
        return is_string($bin) && strlen($bin) >= 6 && unpack('V', substr($bin, 0, 4))[1] === self::SIGNATURE;
    }

    /**
     * @return array<int, array{name:string, mime:string, content_id:string, data:string}>
     */
    public static function extract($bin, $depth = 0)
    {
        if (!self::isTnef($bin) || $depth > self::MAX_DEPTH) {
            return [];
        }
        $len = strlen($bin);
        $offset = 6; // signature + legacy key
        $attachments = [];
        $current = null;

        while ($offset + 9 <= $len) {
            $level = ord($bin[$offset]);
            $id = unpack('V', substr($bin, $offset + 1, 4))[1];
            $size = unpack('V', substr($bin, $offset + 5, 4))[1];
            $offset += 9;
            if ($size < 0 || $offset + $size > $len) {
                break; // truncated file: keep what we have
            }
            $data = substr($bin, $offset, $size);
            $offset += $size + 2; // skip checksum

            if ($level !== 2) {
                continue;
            }
            if ($id === self::ATT_ATTACH_REND_DATA) {
                if ($current !== null) $attachments[] = $current;
                $current = ['title' => '', 'data' => null, 'props' => []];
            } elseif ($current !== null && $id === self::ATT_ATTACH_TITLE) {
                $current['title'] = self::cString($data);
            } elseif ($current !== null && $id === self::ATT_ATTACH_DATA) {
                $current['data'] = $data;
            } elseif ($current !== null && $id === self::ATT_ATTACHMENT) {
                $current['props'] = self::props($data);
            }
        }
        if ($current !== null) $attachments[] = $current;

        $files = [];
        foreach ($attachments as $index => $attachment) {
            $props = $attachment['props'];
            $method = (int) ($props[self::PR_ATTACH_METHOD] ?? 0);
            $data = $attachment['data'];

            // Attached Outlook message: unpack its own files too.
            if ($method === self::ATTACH_EMBEDDED_MSG && isset($props[self::PR_ATTACH_DATA]) && is_string($props[self::PR_ATTACH_DATA])) {
                $nested = substr($props[self::PR_ATTACH_DATA], 16); // skip interface GUID
                foreach (self::extract($nested, $depth + 1) as $file) {
                    $files[] = $file;
                }
                continue;
            }
            if ($data === null && isset($props[self::PR_ATTACH_DATA]) && is_string($props[self::PR_ATTACH_DATA])) {
                $data = $props[self::PR_ATTACH_DATA];
            }
            if ($data === null || $data === '') {
                continue;
            }
            $name = self::firstText([
                $props[self::PR_ATTACH_LONG_FILENAME] ?? '',
                $attachment['title'],
                $props[self::PR_ATTACH_FILENAME] ?? '',
                $props[self::PR_DISPLAY_NAME] ?? '',
            ]);
            if ($name === '') {
                $name = 'attachment-'.($index + 1);
            }
            $files[] = [
                'name' => self::safeName($name),
                'mime' => self::mime($props[self::PR_ATTACH_MIME_TAG] ?? '', $name, $data),
                'content_id' => trim((string) ($props[self::PR_ATTACH_CONTENT_ID] ?? ''), " <>\0"),
                'data' => $data,
            ];
        }

        return $files;
    }

    /**
     * Read a MAPI property block. Returns [propertyId => first value].
     */
    public static function props($bin)
    {
        $len = strlen($bin);
        if ($len < 4) return [];
        $offset = 0;
        $count = self::u32($bin, $offset);
        $out = [];
        $fixed = [0x02 => 4, 0x03 => 4, 0x04 => 4, 0x0A => 4, 0x0B => 4, 0x05 => 8, 0x06 => 8, 0x07 => 8, 0x14 => 8, 0x40 => 8, 0x48 => 16];
        $variable = [0x0D, 0x1E, 0x1F, 0x102];

        for ($i = 0; $i < $count && $offset + 4 <= $len; $i++) {
            $type = self::u16($bin, $offset);
            $id = self::u16($bin, $offset);
            if ($id >= 0x8000) { // named property: GUID + kind + id or name
                $offset += 16;
                $kind = self::u32($bin, $offset);
                if ($kind === 0) {
                    $offset += 4;
                } else {
                    $nameLen = self::u32($bin, $offset);
                    $offset += self::pad($nameLen);
                }
            }
            $multi = ($type & 0x1000) !== 0;
            $base = $type & 0x0FFF;
            $isVariable = in_array($base, $variable, true);
            if (!$isVariable && !isset($fixed[$base])) {
                break; // unknown type: stop rather than misread
            }
            $values = ($multi || $isVariable) ? self::u32($bin, $offset) : 1;
            $first = null;
            for ($v = 0; $v < $values && $offset <= $len; $v++) {
                if ($isVariable) {
                    $size = self::u32($bin, $offset);
                    $value = substr($bin, $offset, $size);
                    $offset += self::pad($size);
                    if ($base === 0x1F) {
                        // UTF-16: trim whole null characters only, never a single byte of the last letter.
                        if (strlen($value) % 2) $value = substr($value, 0, -1);
                        $value = rtrim(mb_convert_encoding($value, 'UTF-8', 'UTF-16LE'), "\0");
                    } elseif ($base === 0x1E) {
                        $value = rtrim($value, "\0");
                        if (!mb_check_encoding($value, 'UTF-8')) $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
                    }
                } else {
                    $raw = substr($bin, $offset, $fixed[$base]);
                    $offset += $fixed[$base];
                    $value = in_array($base, [0x02, 0x03, 0x0A, 0x0B], true) && strlen($raw) >= 4 ? unpack('V', $raw)[1] : $raw;
                    if ($base === 0x02 || $base === 0x0B) $value &= 0xFFFF;
                }
                if ($v === 0) $first = $value;
            }
            if (!isset($out[$id])) $out[$id] = $first;
        }

        return $out;
    }

    private static function u32($bin, &$offset)
    {
        if ($offset + 4 > strlen($bin)) { $offset = strlen($bin) + 1; return 0; }
        $value = unpack('V', substr($bin, $offset, 4))[1];
        $offset += 4;
        return $value;
    }

    private static function u16($bin, &$offset)
    {
        if ($offset + 2 > strlen($bin)) { $offset = strlen($bin) + 1; return 0; }
        $value = unpack('v', substr($bin, $offset, 2))[1];
        $offset += 2;
        return $value;
    }

    private static function pad($size)
    {
        return $size + ((4 - ($size % 4)) % 4);
    }

    private static function cString($data)
    {
        $value = rtrim($data, "\0");
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    private static function firstText(array $values)
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') return trim($value);
        }
        return '';
    }

    public static function safeName($name)
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name);
        $name = trim($name, " .");
        return $name === '' ? 'attachment' : mb_substr($name, 0, 200);
    }

    private static function mime($tag, $name, $data)
    {
        $tag = strtolower(trim((string) $tag));
        if ($tag !== '' && strpos($tag, '/') !== false && $tag !== 'application/octet-stream') return $tag;
        if (class_exists('\finfo')) {
            $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
            if ($detected && $detected !== 'application/octet-stream') return $detected;
        }
        $map = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'csv' => 'text/csv', 'txt' => 'text/plain'];
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return $map[$ext] ?? 'application/octet-stream';
    }
}
