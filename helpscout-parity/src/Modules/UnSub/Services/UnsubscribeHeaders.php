<?php
namespace Modules\UnSub\Services;

class UnsubscribeHeaders
{
    public static function parse($raw)
    {
        $headers = [];
        $raw = preg_split('/\r?\n\r?\n/', (string)$raw, 2)[0];
        $raw = preg_replace('/\r?\n[ \t]+/', ' ', $raw);
        foreach (preg_split('/\r?\n/', $raw) as $line) {
            if (preg_match('/^([A-Za-z0-9-]+):[ \t]*(.*)$/D', $line, $m)) {
                $headers[strtolower($m[1])][] = trim($m[2]);
            }
        }
        return $headers;
    }

    public static function httpsUrl($url)
    {
        if (!is_string($url) || strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) return null;
        $p = parse_url($url);
        if (!$p || strtolower($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || (isset($p['port']) && $p['port'] !== 443)) return null;
        $host = strtolower($p['host']);
        if (strlen($host) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/D', $host)) return null;
        return $url;
    }

    // Some senders write these fields as RFC 2047 encoded words, e.g. "=?us-ascii?Q?=3Chttps=3A=2F=2F...?=" split over
    // folded lines (DigitalOcean's newsletter through Inflection and SendGrid, 1 Oct 2026). Decode
    // them before reading the links. Plain values pass through unchanged.
    public static function decoded($value)
    {
        $value = (string)$value;
        if (strpos($value, '=?') === false || !function_exists('iconv_mime_decode')) return $value;
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        return is_string($decoded) && $decoded !== '' ? trim($decoded) : $value;
    }

    public static function candidate($raw)
    {
        $h = self::parse($raw);
        $result = ['url'=>null, 'manual_url'=>null, 'mailto'=>null, 'one_click'=>false, 'list_id'=>trim($h['list-id'][0] ?? ''), 'message_id'=>trim($h['message-id'][0] ?? ''), 'reason'=>'No standard unsubscribe link in this message.'];
        if (count($h['list-unsubscribe'] ?? []) !== 1) return $result;
        foreach (['list-unsubscribe', 'list-unsubscribe-post'] as $field) {
            foreach ($h[$field] ?? [] as $i => $value) $h[$field][$i] = self::decoded($value);
        }
        preg_match_all('/<([^<>]+)>/', $h['list-unsubscribe'][0], $matches);
        $https = [];
        foreach ($matches[1] as $url) {
            if (self::httpsUrl($url)) $https[] = $url;
            elseif (preg_match('/^mailto:[^\s<>]+$/iD', $url) && !preg_match('/[\r\n]/', rawurldecode($url))) $result['mailto'] = $url;
        }
        $result['manual_url'] = $https[0] ?? null;
        if (count($https) === 1) $result['url'] = $https[0];
        $result['one_click'] = $result['url'] && count($h['list-unsubscribe-post'] ?? []) === 1 && strcasecmp($h['list-unsubscribe-post'][0], 'List-Unsubscribe=One-Click') === 0;
        if ($result['one_click']) $result['reason'] = 'Supports an unsubscribe request after confirmation.';
        elseif ($result['manual_url']) $result['reason'] = 'This mailing list requires its unsubscribe page.';
        elseif ($result['mailto']) $result['reason'] = 'This mailing list requires an unsubscribe email.';
        return $result;
    }

    // Call only on headers freshly read from the configured Gmail IMAP service.
    // Gmail's first Authentication-Results is the trust boundary, not a sender's
    // claimed result in an imported message. Bind the passing signature to both
    // unsubscribe fields as required by RFC 8058.
    public static function gmailAuthenticates($raw)
    {
        $h = self::parse($raw);
        $auth = $h['authentication-results'][0] ?? '';
        if (!preg_match('/^mx\.google\.com\s*;/i', $auth)) return false;
        foreach ($h['dkim-signature'] ?? [] as $signature) {
            $tags = [];
            foreach (explode(';', $signature) as $part) {
                if (preg_match('/^\s*([a-z]+)\s*=\s*(.*?)\s*$/is', $part, $m)) $tags[strtolower($m[1])] = $m[2];
            }
            $signed = array_map('trim', explode(':', strtolower($tags['h'] ?? '')));
            if (!in_array('list-unsubscribe', $signed, true) || !in_array('list-unsubscribe-post', $signed, true)) continue;
            $d = strtolower($tags['d'] ?? ''); $s = $tags['s'] ?? ''; $b = preg_replace('/\s+/', '', $tags['b'] ?? '');
            if (!$d || !$s || !$b) continue;
            foreach (explode(';', $auth) as $method) {
                if (!preg_match('/^\s*dkim=pass\b/i', $method)) continue;
                if (!preg_match('/\bheader\.(?:i|d)=([^\s;]+)/i', $method, $identity) || !preg_match('/\bheader\.s=([^\s;]+)/i', $method, $selector) || !preg_match('/\bheader\.b="?([a-zA-Z0-9+\/]+)/', $method, $prefix)) continue;
                $domain = strtolower(ltrim(trim($identity[1], '"'), '@'));
                if (strpos($domain, '@') !== false) $domain = substr(strrchr($domain, '@'), 1);
                if ($domain === $d && trim($selector[1], '"') === $s && strlen($prefix[1]) >= 8 && strpos($b, $prefix[1]) === 0) return true;
            }
        }
        return false;
    }

    public static function publicIpv4($ip)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
        $n = sprintf('%u', ip2long($ip));
        // Explicitly reject shared address space and non-global special ranges.
        foreach ([['100.64.0.0',10],['192.0.0.0',24],['192.0.2.0',24],['198.18.0.0',15],['198.51.100.0',24],['203.0.113.0',24],['224.0.0.0',3]] as $range) {
            $mask = (0xffffffff << (32-$range[1])) & 0xffffffff;
            if (((int)$n & $mask) === (ip2long($range[0]) & $mask)) return false;
        }
        return true;
    }
}
