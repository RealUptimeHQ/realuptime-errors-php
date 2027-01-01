<?php

declare(strict_types=1);

namespace RealUptime\Errors;

/**
 * PII scrub-by-default, client-side (the internal-docs repo's errors-plan.md, "PII
 * scrub-by-default, specified"). Ported byte-for-byte from
 * errors-js/scrub.ts and errors-py/realuptime_errors.py;
 * the shared vectors in scrub-vectors.json (vendored into this package,
 * tests/ScrubVectorsParityTest.php pins it byte-equal to the JS source of
 * truth) pin all three SDKs and the server's second net to identical
 * behavior. Runs BEFORE serialization so a sensitive value never transits
 * the wire.
 *
 * The pattern rules, in the order they run over every scrubbed
 * string: secrets of well-known services by their shape and the secret part
 * of webhook addresses, JWT three-dot shape, prefixed secret keys, Luhn-valid
 * card-shaped digit runs, long hex runs (32+), long base64-ish runs (40+, no
 * slash), values named as a credential.
 *
 * Field removal (whole-value replacement) is a SEPARATE, explicit step
 * applied by Event::scrub(): removed headers (authorization,
 * proxy-authorization, cookie, set-cookie) and v2 identity fields
 * (user.email, user.username), both allow-listable by exact name. Keys are
 * never scrubbed, only values; see the module doc in the JS source for the
 * full rationale.
 */
final class Scrub
{
    public const SCRUBBED = '[scrubbed]';

    /** Headers whose value is removed whole unless allow-listed. */
    public const REMOVED_HEADERS = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie'];

    /** Identity fields removed whole unless allow-listed by these exact
     * dotted names. `user.id` is deliberately absent. */
    public const REMOVED_USER_FIELDS = ['user.email', 'user.username'];

    private const JWT_RE = '/\beyJ[A-Za-z0-9_-]{4,}\.[A-Za-z0-9_-]{4,}\.[A-Za-z0-9_-]{4,}\b/';
    private const PREFIXED_KEY_RE = '/\b(?:sk|pk|rk|ghp|gho|ghs|xox[a-z]|rua|rue|ru_live|whsec)_[A-Za-z0-9_-]{8,}/';
    private const AWS_KEY_RE = '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/';
    private const CARD_RE = '/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/';
    private const HEX_RE = '/\b[0-9a-fA-F]{32,}\b/';
    private const BASE64_RE = '/(?<![A-Za-z0-9+_=-])[A-Za-z0-9+_-]{40,}={0,2}/';
    private const URL_CREDS_RE = '#\b([a-zA-Z][a-zA-Z0-9+.-]{0,31})://[^\s/@:]*:[^\s/@]+@#';

    /** The secrets known by their shape: secretFormats in scrub-vectors.json,
     * which names each one and is compared with these lists by the tests.
     * Change it there and in all five SDKs together. */
    public const SECRET_BEFORE = '(^|[^A-Za-z0-9]|\\\\(?:[nrt]|u[0-9A-Fa-f]{4})|%(?:25)*[0-7][0-9A-Fa-f]|\\[[0-9;]{1,16}m)';
    public const SECRET_AFTER = '[A-Za-z0-9+_-]*';
    public const SECRET_TOKENS = [
        'gh[pousr]_[A-Za-z0-9_-]{16,}(?:\\.[A-Za-z0-9_-]{16,}){0,2}|github_pat_[A-Za-z0-9_]{20,}',
        'gl(?:pat|dt|rt|rtr|cbt|ptt|ft|imt|agent|oas|soat|ffct|wt)-[A-Za-z0-9_-]{16,}(?:\\.[A-Za-z0-9_-]{2,}){0,2}|GR1348941[A-Za-z0-9_-]{16,}',
        'xox[a-z](?:\\.xox[a-z])?-(?:[A-Za-z0-9-]|\\[scrubbed\\]){6,}|x(?:app|wfp)-[0-9]-(?:[A-Za-z0-9-]|\\[scrubbed\\]){6,}',
        '(?:bot)?[0-9]{8,12}(?::|%(?:25)*3[Aa])AA[A-Za-z0-9_-]{20,}',
        '(?:[MNO][DTjz][AEIMQUYcgk][0-5w-z]){5,}[A-Za-z0-9]{0,4}\\.[A-Za-z0-9_-]{6}\\.[A-Za-z0-9_-]{20,}',
        'AIza[A-Za-z0-9_-]{30,}|AQ\\.A[A-Za-z0-9_-]{20,}|ya29\\.[A-Za-z0-9_-]{20,}|GOCSPX-[A-Za-z0-9_-]{20,}|1//0[A-Za-z0-9_-]{20,}',
        'sk-(?:ant|proj|svcacct|admin|None|or|lf)-[A-Za-z0-9_-]{16,}|sk-[A-Za-z0-9]{20,}',
        '(?:hf|r8|gsk)_[A-Za-z0-9]{30,}|(?:pplx|xai|csk)-[A-Za-z0-9]{30,}|(?:nvapi|tvly)-[A-Za-z0-9_-]{24,}|lsv2_(?:pt|sk)_[A-Za-z0-9_]{24,}|pcsk_[A-Za-z0-9_]{24,}',
        '[spr]k_(?:live|test|prod|org)_[A-Za-z0-9_-]{8,}|(?:sub_)?whsec_[A-Za-z0-9_+/=-]{8,}',
        'ru_(?:live|staff|client|ev|wb|scim)_[a-z_-]{0,60}[A-Z0-9][A-Za-z0-9_-]{7,}|ru[ae]_[0-9a-f]{8,}|hb_[a-z_-]{0,60}[A-Z0-9][A-Za-z0-9_-]{7,}',
        '(?:AKIA|ASIA|ABIA|ACCA)[0-9A-Z]{16}\\b|ABSK[A-Za-z0-9+/]{30,}={0,2}|bedrock-api-key-[A-Za-z0-9+/=_-]{16,}',
        '[A-Za-z0-9_~.]{3}[0-9]Q~[A-Za-z0-9_~.-]{30,}',
        'cf(?:k|ut|at|oat|ast)_[A-Za-z0-9_-]{30,}|do[oprs]_v1_[0-9a-f]{30,}|fo1_[A-Za-z0-9_-]{30,}|fm[12][ar]?_(?:[A-Za-z0-9+/=]|\\[scrubbed\\]){20,}|HRKU-[A-Za-z0-9_-]{30,}|nf[a-z]_[A-Za-z0-9]{30,}|vc[a-z]_[A-Za-z0-9]{24,}|vercel_blob_rw_[A-Za-z0-9_]{20,}',
        'sbp_[0-9a-f]{30,}|sb_secret_[A-Za-z0-9_-]{20,}|pscale_(?:tkn|pw|oauth)_[A-Za-z0-9_=.-]{20,}|dapi[0-9a-f]{32}',
        'shp[a-z]{2}_[A-Za-z0-9]{24,}|sq0[a-z]{3}-[A-Za-z0-9_-]{20,}|EAA[A-Za-z0-9_-]{40,}',
        'SG\\.[A-Za-z0-9_-]{16,}\\.[A-Za-z0-9_-]{16,}|re_[A-Za-z0-9]{8}_[A-Za-z0-9]{20,}|x(?:keysib|smtpsib)-[A-Za-z0-9-]{20,}|key-[0-9a-f]{32}',
        'npm_[A-Za-z0-9]{30,}|pypi-AgE[A-Za-z0-9_-]{16,}|rubygems_[0-9a-f]{40,}|cio[A-Za-z0-9]{32}|oy2[a-z0-9]{43}|dckr_[a-z]{3}_[A-Za-z0-9_-]{20,}',
        'lin_(?:api|oauth)_[A-Za-z0-9]{30,}|ntn_[A-Za-z0-9]{30,}|secret_[A-Za-z0-9]{40,}|AT(?:ATT|CTT)3[A-Za-z0-9_=-]{20,}|PMAK-[0-9a-f]{20,}-[0-9a-f]{20,}|NR(?:AK|II|AA|RA|BR)-[A-Za-z0-9_-]{20,}|sntry[a-z]_[A-Za-z0-9_+/=.-]{20,}|gl(?:sa|c)_[A-Za-z0-9_+/=]{30,}|hv[sbr]\\.[A-Za-z0-9_-]{20,}|dt0[a-z][0-9]{2}\\.[A-Za-z0-9]{20,}\\.[A-Za-z0-9]{20,}|pul-[0-9a-f]{40}|ops_eyJ[A-Za-z0-9+/=_-]{20,}|access-(?:sandbox|development|production)-[0-9a-f-]{20,}|FLWSECK(?:_TEST)?-[A-Za-z0-9-]{12,}|oauth:[a-z0-9]{30}',
        'eyJ[A-Za-z0-9]{4,}\\.(?:eyJ[A-Za-z0-9_-]{4,}(?:\\.[A-Za-z0-9_-]+)?|[A-Za-z0-9_-]*(?:\\.[A-Za-z0-9_-]{4,}){1,3})',
        '-----BEGIN [A-Z0-9 ]{0,40}PRIVATE KEY(?: BLOCK)?-----(?:[^-]*(?:-[^-]+)*-----END [A-Z0-9 ]{0,40}PRIVATE KEY(?: BLOCK)?-----|(?:[ \\t\\r\\n]|\\\\[nr])+(?:[A-Za-z0-9+/]{20,}|\\[scrubbed\\])(?:[A-Za-z0-9+/= \\t\\r\\n\\\\]|\\[scrubbed\\])*)',
    ];
    public const SECRET_ADDRESSES = [
        '(hooks\\.slack\\.com(?:/|\\\\/|%(?:25)*2[Ff])(?:services|workflows|triggers)(?:/|\\\\/|%(?:25)*2[Ff]))(?:[A-Za-z0-9_+/=~-]|[.@:][A-Za-z0-9]|%(?:25)*(?:2[BbFf]|3[AaDd]|40)|\\\\/|\\[scrubbed\\]){8,}',
        '(discord(?:app)?\\.com/api/(?:v[0-9]{1,2}/)?webhooks/(?:[0-9]{5,20}|\\[scrubbed\\])/)[A-Za-z0-9_+-]{8,}',
        '(webhook\\.office\\.com/webhookb2/)(?:[A-Za-z0-9_+/=~-]|[.@:][A-Za-z0-9]|%(?:25)*(?:2[BbFf]|3[AaDd]|40)|\\\\/|\\[scrubbed\\]){8,}',
        '(hooks\\.zapier\\.com/hooks/(?:catch|standard)/|hook\\.[a-z0-9.]{2,12}\\.make\\.com/|maker\\.ifttt\\.com/[a-z/_0-9A-Z-]{1,80}/key/)(?:[A-Za-z0-9_+/=~-]|[.@:][A-Za-z0-9]|%(?:25)*(?:2[BbFf]|3[AaDd]|40)|\\\\/|\\[scrubbed\\]){8,}',
        '(AccountKey=)(?:[A-Za-z0-9_+/=~-]|[.@:][A-Za-z0-9]|%(?:25)*(?:2[BbFf]|3[AaDd]|40)|\\\\/|\\[scrubbed\\]){20,}',
        '([Bb]earer(?:[ +]|%20))(?:[A-Za-z0-9_+/=~-]|[.@:][A-Za-z0-9]|%(?:25)*(?:2[BbFf]|3[AaDd]|40)|\\\\/|\\[scrubbed\\]){20,}',
    ];
    private const ADDRESS_HINTS = ['.com', 'AccountKey=', 'earer'];
    private const KEEP_ADDRESS = '$1$2$3$4$5$6' . self::SCRUBBED;

    private static ?string $tokens = null;

    /** Key-name denylist (REA-474): see errors-js/scrub.ts's
     * module doc for the full rationale. Matched against whole camelCase/
     * snake_case segments (and contiguous joins of them) so "tokenizer"
     * and "authentic" never match "token" / "auth". */
    private const KEY_DENYLIST = [
        'password', 'passwd', 'secret', 'token', 'apikey', 'auth', 'authorization',
        'credential', 'credentials', 'privatekey', 'accesskey', 'session',
        // REA-1260: names that carry credentials in query strings and form text.
        'pw', 'pwd', 'passphrase', 'sig', 'signature', 'sid', 'otp',
    ];

    /** The named-value rule: see scrubNamed in errors-js/scrub.ts, whose
     * steps and order this follows. It works on bytes, so text that is not
     * valid UTF-8 gets it too; UNICODE_SPACE_RE is JavaScript's \s in UTF-8. */
    private const WEAK_NAMES = ['auth', 'session', 'sig', 'signature', 'sid'];
    private const ERROR_TAILS = ['error', 'errors', 'exception'];
    private const MESSAGE_TAILS = [
        'error', 'errors', 'exception', 'exceptions', 'warning', 'failure', 'failures', 'failed', 'expired',
        'invalid', 'missing', 'required', 'rejected', 'denied', 'revoked', 'mismatch', 'malformed', 'unauthorized',
        'unsupported', 'unknown', 'disabled', 'found',
    ];
    private const PROSE_WORDS = [
        'null', 'none', 'nil', 'undefined', 'true', 'false', 'nan', 'string', 'number', 'boolean', 'bool', 'str',
        'int', 'bytes', 'any', 'object', 'expired', 'invalid', 'missing', 'required', 'empty', 'blank', 'malformed',
        'revoked', 'rejected', 'denied', 'failed', 'incorrect', 'wrong', 'mismatch', 'unexpected', 'unauthorized',
        'unsupported', 'unknown', 'disabled', 'optional', 'not', 'no', 'is', 'are', 'was', 'has', 'have', 'must',
        'should', 'cannot', 'can', 'could', 'may', 'the', 'a', 'an',
    ];
    private const SCHEMES = ['bearer', 'basic', 'negotiate', 'ntlm', 'token', 'apikey', 'jwt', 'dpop'];
    private const PARAM_SCHEMES = ['digest', 'hawk', 'oauth', 'signature', 'aws4-hmac-sha256'];
    private const PAIR_HEAD_RE = '/([A-Za-z0-9_.\[\]-]{1,64})(?![A-Za-z0-9_.\[\]-])(\\\\{0,7}["\'`])?([ \t]{0,32})(=>|:=|={1,3}|:)([ \t]{0,32})/';
    private const QUOTE_OPEN_RE = '/\G(?:[bBuUrRfFnN]|[bB][rR]|[rR][bB]|(\\\\{1,7}))?["\'`]/';
    private const SCHEME_RE = '/\G([A-Za-z0-9-]{1,20})[ \t]{1,32}/';
    private const PORT_RE = '/\G[0-9]{1,5}(?:[^A-Za-z0-9]|\z)/';
    private const PROSE_RE = '/\G([A-Za-z0-9_]{1,16})[.!?:)\]}]{0,8}(?=[\x00- \\\\&#;,"\'<>]|\z)/';
    private const UNICODE_SPACE_RE = '/\G(?:\xC2\xA0|\xE1\x9A\x80|\xE2\x80[\x80-\x8A\xA8\xA9\xAF]|\xE2\x81\x9F|\xE3\x80\x80|\xEF\xBB\xBF)/';
    private const WORD_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';
    private const BARE_STOPS = '&#;,"\'<>';

    private function __construct()
    {
    }

    /** @return list<string> */
    private static function keySegments(string $key): array
    {
        $spaced = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key);
        $parts = preg_split('/[^a-zA-Z0-9]+/', $spaced, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_map('strtolower', $parts);
    }

    public static function isKeyDenylisted(string $key): bool
    {
        return self::segmentsDenylisted(self::keySegments($key));
    }

    /** @param list<string> $segments */
    private static function segmentsDenylisted(array $segments): bool
    {
        $count = count($segments);
        for ($i = 0; $i < $count; $i++) {
            $joined = '';
            for ($j = $i; $j < $count; $j++) {
                $joined .= $segments[$j];
                if (in_array($joined, self::KEY_DENYLIST, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function luhnValid(string $digits): bool
    {
        $sum = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = ord($digits[$i]) - 48;
            if ($double) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $double = !$double;
        }
        return $sum % 10 === 0;
    }

    /** Applies the pattern rules to one string. Pure; exported so the
     * vector tests can drive it directly. */
    public static function scrubString(string $value): string
    {
        $out = (string) preg_replace_callback(self::URL_CREDS_RE, static function (array $m): string {
            return $m[1] . '://' . self::SCRUBBED . '@';
        }, $value);
        $out = preg_replace(self::tokens(), '${1}' . self::SCRUBBED, $out) ?? self::SCRUBBED;
        foreach (self::ADDRESS_HINTS as $hint) {
            if (str_contains($out, $hint)) {
                $out = preg_replace('!(?:' . implode('|', self::SECRET_ADDRESSES) . ')!', self::KEEP_ADDRESS, $out) ?? self::SCRUBBED;
                break;
            }
        }
        $out = (string) preg_replace(self::JWT_RE, self::SCRUBBED, $out);
        $out = (string) preg_replace(self::PREFIXED_KEY_RE, self::SCRUBBED, $out);
        $out = (string) preg_replace(self::AWS_KEY_RE, self::SCRUBBED, $out);
        $out = (string) preg_replace_callback(self::CARD_RE, static function (array $m): string {
            $run = $m[0];
            $digits = str_replace([' ', '-'], '', $run);
            $len = strlen($digits);
            if ($len >= 13 && $len <= 19 && self::luhnValid($digits)) {
                return self::SCRUBBED;
            }
            return $run;
        }, $out);
        $out = (string) preg_replace(self::HEX_RE, self::SCRUBBED, $out);
        $out = (string) preg_replace(self::BASE64_RE, self::SCRUBBED, $out);
        return self::scrubNamed($out);
    }

    private static function tokens(): string
    {
        return self::$tokens ??= '!' . self::SECRET_BEFORE . '(?:' . implode('|', self::SECRET_TOKENS) . ')' . self::SECRET_AFTER . '!';
    }

    private static function scrubNamed(string $s): string
    {
        $out = '';
        $last = 0;
        $pos = 0;
        while (preg_match(self::PAIR_HEAD_RE, $s, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $pos) === 1) {
            $pos = $m[4][1] + strlen((string) $m[4][0]);
            $span = self::namedValue($s, $m, $last);
            if ($span === null) {
                continue;
            }
            [$from, $to, $pos] = $span;
            if ($to > $from) {
                $out .= substr($s, $last, $from - $last) . self::SCRUBBED;
                $last = $to;
            }
        }
        return $last === 0 ? $s : $out . substr($s, $last);
    }

    /**
     * The value to replace and where to go on, or null when it is no pair.
     *
     * @param array<int, array{0: string|null, 1: int}> $m
     * @return array{0: int, 1: int, 2: int}|null
     */
    private static function namedValue(string $s, array $m, int $last): ?array
    {
        $start = $m[1][1];
        $value = $start + strlen((string) $m[0][0]);
        $name = (string) $m[1][0];
        $quoted = $m[2][0] !== null;
        $spaced = $m[3][0] !== '' || $m[5][0] !== '';
        $sep = $m[4][0];
        $colon = $sep === ':';
        $segments = self::keySegments($name);
        if ($segments === ['key'] || $segments === ['id']) {
            // "API key: x", "Session ID: x": the word before belongs to the name.
            $from = max($last, $start - 17);
            if (preg_match('/([A-Za-z]{1,16}) \z/', substr($s, $from, $start - $from), $word) === 1) {
                array_unshift($segments, strtolower($word[1]));
            }
        }
        if (!self::segmentsDenylisted($segments)) {
            return null;
        }
        if (preg_match(self::QUOTE_OPEN_RE, $s, $open, 0, $value) === 1) {
            if ($colon && !$quoted && in_array($segments[count($segments) - 1], self::ERROR_TAILS, true)) {
                return null;
            }
            $from = $value + strlen($open[0]);
            [$to, $next] = self::quotedEnd($s, $from, strlen($s), strlen($open[1] ?? ''), $s[$from - 1]);
            return [$from, $to, $next];
        }
        $weak = false;
        if ($colon) {
            if (!$quoted) {
                if (substr($s, $value, 1) === ':' || (!$spaced && substr($s, $value, 2) === '//')) {
                    return null;
                }
                if (in_array($segments[count($segments) - 1], self::MESSAGE_TAILS, true)) {
                    return null;
                }
                [$weak, $whole] = self::credentialIn($segments);
                if (
                    !$whole && !$spaced && strpbrk($name, '.-') !== false
                    && preg_match(self::PORT_RE, $s, $port, 0, $value) === 1
                ) {
                    return null;
                }
            }
        } elseif ($sep === '=>') {
            if (!$quoted && $name[0] !== '[' && ($start === 0 || $s[$start - 1] !== ':')) {
                return null;
            }
        } elseif ($spaced) {
            return null;
        }
        $authorization = $segments[count($segments) - 1] === 'authorization';
        $to = self::bareValueEnd($s, $start, $value, $quoted, $colon || $sep === '=>', $weak, $authorization);
        return $to > $value ? [$value, $to, $to] : null;
    }

    /**
     * Weak: only everyday words mark this name. Last: its last segment does.
     *
     * @param list<string> $segments
     * @return array{0: bool, 1: bool}
     */
    private static function credentialIn(array $segments): array
    {
        $weak = true;
        $last = false;
        $count = count($segments);
        for ($i = 0; $i < $count; $i++) {
            $joined = '';
            for ($j = $i; $j < $count; $j++) {
                $joined .= $segments[$j];
                if (in_array($joined, self::KEY_DENYLIST, true)) {
                    $weak = $weak && in_array($joined, self::WEAK_NAMES, true);
                    $last = $last || $j === $count - 1;
                }
            }
        }
        return [$weak, $last];
    }

    /** @return array{0: int, 1: int} */
    private static function quotedEnd(string $s, int $i, int $size, int $slashes, string $quote): array
    {
        for ($run = 0; $i < $size; $i++) {
            if ($s[$i] === '\\') {
                $run++;
                continue;
            }
            if ($s[$i] === $quote) {
                if ($run < $slashes) {
                    return [$i - $run, $i - $run];
                }
                $next = $i + 1 < $size ? $s[$i + 1] : '';
                $word = $next !== '' && strpos(self::WORD_CHARS, $next) !== false;
                if ($run % (2 * $slashes + 2) === $slashes && !$word) {
                    if ($slashes !== 0 || $next !== $quote) {
                        return [$i - $slashes, $i + 1];
                    }
                    $i++;
                }
            }
            $run = 0;
        }
        return [$size, $size];
    }

    private static function groupEnd(string $s, int $i): int
    {
        $size = strlen($s);
        $depth = 0;
        $run = 0;
        while ($i < $size) {
            $c = $s[$i];
            if ($c === '\\') {
                $run++;
                $i++;
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i + 1;
                }
            } elseif ($c === '"' || $c === "'" || $c === '`') {
                $i = self::quotedEnd($s, $i + 1, $size, $run, $c)[1];
                $run = 0;
                continue;
            }
            $run = 0;
            $i++;
        }
        return $size;
    }

    private static function bareEnd(string $s, int $i, bool $trim): int
    {
        $size = strlen($s);
        $core = $i;
        while ($i < $size) {
            $c = $s[$i];
            if (strpos(self::BARE_STOPS . " \t\n\v\f\r", $c) !== false) {
                return $core;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $i = self::groupEnd($s, $i);
            } else {
                if (ord($c) >= 128 && preg_match(self::UNICODE_SPACE_RE, $s, $m, 0, $i) === 1) {
                    return $core;
                }
                $i++;
                if ($trim && strpos(')]}\\', $c) !== false) {
                    continue;
                }
            }
            $core = $i;
        }
        return $core;
    }

    private static function proseAt(string $s, int $i): bool
    {
        return preg_match(self::PROSE_RE, $s, $m, 0, $i) === 1
            && in_array(strtolower($m[1]), self::PROSE_WORDS, true);
    }

    private static function weakAt(string $s, int $i): bool
    {
        if (substr($s, $i, strlen(self::SCRUBBED)) === self::SCRUBBED) {
            return true;
        }
        $size = strlen($s);
        $end = $i;
        while ($end < $size && $end - $i < 64 && ord($s[$end]) > 32 && ord($s[$end]) < 128) {
            if (strpos(self::BARE_STOPS, $s[$end]) !== false) {
                break;
            }
            $end++;
        }
        $value = substr($s, $i, $end - $i);
        return strlen($value) >= 6 && strpbrk($value, '0123456789+=') !== false
            && preg_match(self::PORT_RE, $value) !== 1;
    }

    /** The end of an Authorization value: its line, or the quotes around it. */
    private static function lineEnd(string $s, int $start, int $value, bool $quoted): int
    {
        $size = $value + strcspn($s, "\r\n", $value);
        $before = $start > 0 && !$quoted ? $s[$start - 1] : '';
        if ($before === '"' || $before === "'" || $before === '`') {
            $slashes = 0;
            while ($slashes < 7 && $start - 2 - $slashes >= 0 && $s[$start - 2 - $slashes] === '\\') {
                $slashes++;
            }
            return self::quotedEnd($s, $value, $size, $slashes, $before)[0];
        }
        $run = 0;
        $i = $value;
        while ($i < $size) {
            $c = $s[$i];
            if ($c === '\\') {
                $run++;
                $i++;
                continue;
            }
            if ($c === '"' || $c === "'" || $c === '`') {
                $at = $i - $run;
                if ($at > $value && (strpos(" \t,(=", $s[$at - 1]) === false || substr($s, $at - 2, 2) === '==')) {
                    return $at;
                }
                $i = self::quotedEnd($s, $i + 1, $size, $run, $c)[1];
                $run = 0;
                continue;
            }
            $run = 0;
            $i++;
        }
        return $size;
    }

    private static function tokenEnd(string $s, int $i, bool $colon): int
    {
        $end = self::bareEnd($s, $i, $colon);
        if (
            ($end === $i || $s[$end - 1] === '=')
            && preg_match(self::QUOTE_OPEN_RE, $s, $open, 0, $end) === 1
        ) {
            $from = $end + strlen($open[0]);
            return self::quotedEnd($s, $from, strlen($s), strlen($open[1] ?? ''), $s[$from - 1])[1];
        }
        return $end;
    }

    private static function bareValueEnd(
        string $s,
        int $start,
        int $i,
        bool $quoted,
        bool $colon,
        bool $weak,
        bool $authorization
    ): int {
        if ($colon && self::proseAt($s, $i)) {
            return $i;
        }
        if (preg_match(self::SCHEME_RE, $s, $m, 0, $i) === 1 && $i + strlen($m[0]) < strlen($s)) {
            $scheme = strtolower($m[1]);
            $at = $i + strlen($m[0]);
            $params = in_array($scheme, self::PARAM_SCHEMES, true);
            if ($params || in_array($scheme, self::SCHEMES, true)) {
                if ($colon && self::proseAt($s, $at)) {
                    return $i;
                }
                if ($authorization || $params) {
                    return self::lineEnd($s, $start, $i, $quoted);
                }
                $end = self::tokenEnd($s, $at, $colon);
                if ($end > $at) {
                    return $end;
                }
            }
        }
        if ($authorization && $colon) {
            return self::lineEnd($s, $start, $i, $quoted);
        }
        return $weak && !self::weakAt($s, $i) ? $i : self::bareEnd($s, $i, $colon);
    }

    /** A flat string map (tags, custom context, device, frame locals): a
     * key denylisted by name (REA-474) replaces the value whole, regardless
     * of shape; otherwise values pass the pattern rules. Keys are always
     * left alone. */
    public static function scrubStringMap(array $map): array
    {
        $out = [];
        foreach ($map as $key => $value) {
            if (!is_string($value)) {
                $out[$key] = $value;
            } elseif (self::isKeyDenylisted((string) $key)) {
                $out[$key] = self::SCRUBBED;
            } else {
                $out[$key] = self::scrubString($value);
            }
        }
        return $out;
    }
}
