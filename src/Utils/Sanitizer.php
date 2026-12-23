<?php

declare(strict_types=1);

namespace AdminIntelligence\LogShipper\Utils;

use Illuminate\Database\QueryException;

/**
 * The one set of redaction rules, used by the handler and for the fallback channel.
 */
class Sanitizer
{
    public const REDACTED = '[REDACTED]';

    /**
     * Names added after the first releases. Merged in code because a published config
     * replaces the shipped sanitize_fields list.
     */
    protected const BUILT_IN_FIELDS = [
        'cookie', 'session', 'xsrf', 'csrf', 'private_key', 'signature', 'passwd', 'pwd', 'passphrase', 'passcode',
        'otp', 'jwt', 'recovery_code', 'access_key', 'app_key', 'encryption_key', 'apikey', 'access_token', 'refresh_token',
    ];

    /**
     * Only sensitive as the whole name: as part of a name (author, auth_method, pin_count) they are too common.
     */
    protected const EXACT_FIELDS = ['auth', 'pass', 'pin'];

    /**
     * Only sensitive as a URL parameter: elsewhere "key" is a cache or array key.
     */
    protected const URL_PARAMETERS = ['key', 'sig'];

    /**
     * Longer strings are cut: above max_payload_size the context is dropped anyway.
     */
    protected const MAX_TEXT_BYTES = 1048576;

    /**
     * Decoding takes many times the memory of the text. Longer JSON is only checked as text.
     */
    protected const MAX_JSON_BYTES = 131072;

    /**
     * [start, end] around the values in driver errors. Values can hold quotes and brackets, so the cut
     * goes up to the last possible end, or takes everything.
     */
    protected const DRIVER_VALUES = [
        ["Duplicate entry '", "' for key"],
        ["\\bIncorrect [\\w ]{1,40}value: '", "' for column"],
        ['\bKey \(.{1,300}?\)=\(', '\) (?:already exists|is |conflicts)|\)\.'],
        ['Failing row contains \(', '\)\.'],
    ];

    /**
     * Too common in other text: only used after an SQLSTATE.
     */
    protected const SQLSTATE_VALUES = [
        ["\\bvalue: '", "' for column"],
        ["\\bnear '", "' at line "],
        ["\\bvalue '", "' to data type"],
        ['row contains \(', '\)\.'],
        ['key value is \(', '\)\.'],
    ];

    public static function sanitize(array $data, array $sensitiveFields): array
    {
        return self::sanitizeRecursive($data, $sensitiveFields);
    }

    public static function sanitizeRecursive(array $data, array $sensitiveFields): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            // Key check first: a sensitive key loses its whole value, arrays included (headers are arrays)
            if (self::isSensitiveKey($key, $sensitiveFields)) {
                $value = self::REDACTED;
            } elseif (is_array($value)) {
                $value = self::sanitizeRecursive($value, $sensitiveFields);
            } elseif (is_string($value)) {
                $value = self::sanitizeText($value, $sensitiveFields);
            }

            // Text can end up as a key too (a JSON body parsed as a form)
            $clean[is_string($key) ? self::sanitizeText($key, $sensitiveFields) : $key] = $value;
        }

        return $clean;
    }

    /**
     * Redact known secret patterns in free text. Random-looking strings (hashes, UUIDs) stay.
     *
     * The patterns use possessive quantifiers and bytes instead of /u, so they stay linear and
     * accept invalid UTF-8. A regex error redacts the whole text.
     */
    public static function sanitizeText(string $text, array $sensitiveFields): string
    {
        // A single word cannot hold a pattern
        if (preg_match('/[^\w.\-]/', $text) === 0) {
            return $text;
        }

        $text = substr($text, 0, self::MAX_TEXT_BYTES);

        if (strlen($text) <= self::MAX_JSON_BYTES && in_array(ltrim($text)[0] ?? '', ['{', '['], true) && is_array($decoded = json_decode($text, true, 64))) {
            $clean = self::sanitizeRecursive($decoded, $sensitiveFields);

            if ($clean !== $decoded) {
                return json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) ?: self::REDACTED;
            }
        }

        $steps = [
            // Call arguments in a dumped stack trace: "#1 file.php(20): login('name', 'value')"
            fn (string $t) => preg_replace(
                '/^(#\d++ (?:\[internal function\]|[^\r\n]*?\(\d++\)): (?:[^\r\n({]++|\{[^}\r\n]*+\}?+)*+)\([^\r\n]*+/m',
                '$1()',
                $t
            ),
            self::redactSqlErrors(...),
            // Header lines, up to the end of the line
            fn (string $t) => preg_replace(
                '/(?<![\w-])((?:(?:proxy-)?authorization|(?:set-)?cookie|x-(?:api-key|auth-token|csrf-token|xsrf-token))(?:\\\\*["\'])?+\]?+[ \t]*+(?:=>|:(?!:))[ \t]*+)(?!\\\\*["\'\[]|array)[^\r\n]++/i',
                '$1' . self::REDACTED,
                $t
            ),
            // user:password@host, and token@host for http(s)
            fn (string $t) => preg_replace_callback(
                '~(?<![a-z0-9+.\-])([a-z][a-z0-9+.\-]*+://)([^\s/?#"\'<>]*)@~i',
                function (array $m) {
                    if (str_contains($m[2], ':')) {
                        return $m[1] . strstr($m[2], ':', true) . ':' . self::REDACTED . '@';
                    }

                    return preg_match('/^https?:/i', $m[1]) && $m[2] !== '' ? $m[1] . self::REDACTED . '@' : $m[0];
                },
                $t
            ),
            fn (string $t) => self::sanitizeUrl($t, $sensitiveFields),
            // Parameters of a URL that is itself an encoded parameter
            fn (string $t) => preg_replace_callback(
                '/(%3F|%26|%23)((?:[\w.\-]|%(?!3D|26|23))++)%3D((?:[^\s&#"\'<>%]|%(?!26|23))*+)/i',
                fn (array $m) => self::isSensitiveParameter($m[2], $sensitiveFields) ? $m[1] . $m[2] . '%3D' . self::REDACTED : $m[0],
                $t
            ),
            fn (string $t) => preg_replace(
                [
                    // Not the prose around them ("Bearer token missing", "Basic authentication required")
                    '/\b(Bearer(?:[ \t]|%20)++)(?!(?:tokens?|auth\w*|realm|error|scheme|header|is|was|not|and|or|of|for|in|missing|invalid|required|expected|expired|credentials?|format|type|with|from|must|has|should)(?![\w\-.~+\/]))[\w\-.~+\/]++=*+/i',
                    '/\b((?i:Basic)(?:[ \t]|%20)++)(?![A-Za-z]?[a-z]++(?![\w+\/=]))[\w+\/\-]{4,}+=*+/',
                ],
                '$1' . self::REDACTED,
                $t
            ),
            fn (string $t) => self::redactPairs($t, $sensitiveFields),
            // Password reset links carry the token in the path; route patterns and file names stay
            fn (string $t) => preg_replace(
                '~((?:reset[-_]password|password[-_/]reset)/)(?!(?:reset|request|email|confirm|update)(?![\w\-.%])|[\w\-.]++(?<=\.php|\.vue|\.js|\.ts))[^\s/?#"\'<>&{}()\[\],;:]++~i',
                '$1' . self::REDACTED,
                $t
            ),
        ];

        foreach ($steps as $step) {
            $text = $step($text);

            if ($text === null) {
                return self::REDACTED;
            }
        }

        return $text;
    }

    /**
     * Redact the values of sensitive query (and fragment) parameters, keep the rest of the URL.
     */
    public static function sanitizeUrl(string $url, array $sensitiveFields): string
    {
        return preg_replace_callback(
            '/(?<=[?&#])([^=&#\s"\'<>]++)=([^&#\s"\'<>]*+)/',
            fn (array $m) => self::isSensitiveParameter($m[1], $sensitiveFields) ? $m[1] . '=' . self::REDACTED : $m[0],
            $url
        ) ?? self::REDACTED;
    }

    /**
     * Mask the values a database driver quotes in its error text. Key, column and table names stay.
     */
    public static function maskDriverError(string $message): string
    {
        $message = self::cutValues($message, [...self::DRIVER_VALUES, ...self::SQLSTATE_VALUES]) ?? self::REDACTED;
        $message = preg_replace('/^(LINE \d++: )[^\r\n]*+/m', '$1' . self::REDACTED, $message);

        // Everything else in quotes, unless a word in front says it is a name
        return $message === null ? self::REDACTED : preg_replace_callback(
            '/(\b(?:key|column|table|field|constraint|relation|index|type|function|view|sequence|schema|database|object|procedure|trigger|role|in)\s++)?+(?<!\w)(["\'])(.*?)(?:\2(?!\w)|\z)/is',
            fn (array $m) => $m[1] !== '' && strlen($m[3]) <= 130 ? $m[0] : $m[1] . $m[2] . self::REDACTED . $m[2],
            $message
        ) ?? self::REDACTED;
    }

    protected static function cutValues(string $text, array $values): ?string
    {
        foreach ($values as [$start, $end]) {
            $text = preg_replace("/({$start})(?:.*(?={$end})|.*)/s", '$1' . self::REDACTED, $text);

            if ($text === null) {
                return null;
            }
        }

        return $text;
    }

    /**
     * Rebuild a query exception's message from its SQL with ? placeholders.
     *
     * "Values: hidden" tells redactSqlErrors() that this SQL is clean, so sanitizing twice keeps it.
     */
    public static function queryExceptionMessage(QueryException $e): string
    {
        $driver = (string) $e->getPrevious()?->getMessage();
        $connection = " (Connection: {$e->getConnectionName()}";

        // The host and database details are only available inside the message
        $rest = substr($e->getMessage(), strlen($driver));
        if ($driver !== '' && str_starts_with($e->getMessage(), $driver) && ($end = strpos($rest, ', SQL: ')) !== false) {
            $connection = substr($rest, 0, $end);
        }

        // Literals written into the SQL are values too; '$.path' is a JSON path
        $sql = preg_replace("/'(?!\\$)[^'\\\\]*+(?:(?:\\\\.|'')[^'\\\\]*+)*+(?:'|\\z)/s", '?', $e->getSql()) ?? self::REDACTED;

        return self::maskDriverError($driver) . $connection . ', Values: hidden, SQL: ' . $sql . ')';
    }

    /**
     * SQL errors that arrive as text: the values in "(Connection: x, SQL: ...)" are not marked, so only
     * the statement's first words can stay.
     */
    protected static function redactSqlErrors(string $text): ?string
    {
        // Driver text on its own, e.g. from PDOException::$errorInfo
        if (!str_contains($text, 'SQLSTATE[') && !str_contains($text, 'SQL: ')) {
            return self::cutValues($text, self::DRIVER_VALUES);
        }

        $parts = preg_split('/(, SQL: |\(SQL: )/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return null;
        }

        $clean = '';
        $inQueryError = false;

        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $hidden = str_ends_with($clean, 'Values: hidden');
                $inQueryError = $inQueryError || $part === '(SQL: ';
                $clean .= $part;

                continue;
            }

            if ($i > 0 && $inQueryError && !$hidden) {
                preg_match('/^(?:(?:insert (?:ignore )?into|replace into|delete from|update)\s++[`"\[]?[\w.]++[`"\]]?|[a-z]++)(?=\s|\z)/i', $part, $m);
                // (string) $exception goes on with ") in file:line" and the stack trace
                $trace = strpos($part, "\nStack trace:\n");
                $tail = $trace === false ? ')' : substr($part, (int) strrpos(substr($part, 0, $trace), ') in '));
                $clean .= ($m[0] ?? '') . ' ' . self::REDACTED;
                $part = $tail;
            }

            $inQueryError = $inQueryError || str_contains($part, '(Connection: ');
            $error = strpos($part, 'SQLSTATE[');
            $clean .= $error === false ? $part : substr($part, 0, $error) . self::maskDriverError(substr($part, $error));
        }

        return $clean;
    }

    /**
     * name=value, "name: value", 'name' => 'value' and JSON pairs with a sensitive name.
     */
    protected static function redactPairs(string $text, array $sensitiveFields): ?string
    {
        return preg_replace_callback(
            <<<'REGEX'
            ~(?<=\\)\w++:[ ](*SKIP)(*FAIL)          # "App\Token: text" is a class name
            |(?<![\w%\[\]-])
            ((?:(?:api|private|credit|card)[ ](?=key|card|number))?+[\w%\[\]-]++)   # name
            ((?:\\*["'])?+\]?+(?:\s*+=>\s*+|[ \t]*+(?:={1,3}|:(?!:))[ \t]*+))       # separator
            (
                \\++["'][^"']*+["']?+
                |"[^"\\]*+(?:\\.[^"\\]*+)*+"?+
                |'[^'\\]*+(?:\\.[^'\\]*+)*+'?+
                |array\s?\([^)]*+\)?+
                |\[[^\]]*+\]?+
                |\{[^}]*+\}?+
                |(?<==>[ ])[^\r\n]++
                |(?:(?:Bearer|Basic|Token|Digest)[ ]++)?+
                 (?:[^\s&"'<>,;\#]|["'](?![\s,;&)\]}>]|\z)|[,;\#](?!\s|\z|[\w.-]++[=:]))++
            )~xis
            REGEX,
            function (array $m) use ($sensitiveFields) {
                [$all, $name, $separator, $value] = $m;
                $name = urldecode($name);

                // "auth: failed" and "TokenException: text" are prose, auth=x and "auth": x are not
                $sensitive = trim($separator) === ':'
                    ? !preg_match('/(?:Exception|Error)$/', $name) && self::matches($name, $sensitiveFields)
                    : self::isSensitiveKey($name, $sensitiveFields);

                // The ? of a prepared statement and MySQL's "(using password: YES)" are no values
                if (!$sensitive || in_array(rtrim($value, '),;'), ['?', 'YES', 'NO'], true)) {
                    return $all;
                }

                if (preg_match('/^\\\\*["\']/', $value, $quote)) {
                    return $m[1] . $separator . $quote[0] . self::REDACTED . $quote[0];
                }

                // Give back the punctuation around "(token=x)."
                $end = str_contains($value, self::REDACTED) || in_array($value[0], ['[', '{'], true) ? '' : substr($value, strlen(rtrim($value, ')]}.')));

                return $m[1] . $separator . self::REDACTED . $end;
            },
            $text
        );
    }

    protected static function isSensitiveParameter(string $name, array $sensitiveFields): bool
    {
        $name = urldecode($name);

        return in_array(strtolower($name), self::URL_PARAMETERS, true) || self::isSensitiveKey($name, $sensitiveFields);
    }

    /**
     * Check if a key is sensitive.
     *
     * Keys and fields are split into lowercase words (camelCase, _, -, spaces, brackets...).
     * A key matches when the field's words appear in it as a run of whole words (each word may
     * also be its plural with a trailing "s"), so apiKey, x-api-key, API_KEY and apiKeys match
     * "api_key", but "secretary" does not match "secret".
     *
     * The built-in names always apply on top of the given fields.
     *
     * Accepts int keys: lists in the log context (e.g. ['ids' => [1, 2, 3]]) are
     * traversed with their integer keys, which can never be a sensitive field name.
     */
    public static function isSensitiveKey(string|int $key, array $sensitiveFields): bool
    {
        return !is_int($key) && (in_array(strtolower($key), self::EXACT_FIELDS, true) || self::matches($key, $sensitiveFields));
    }

    protected static function matches(string $key, array $sensitiveFields): bool
    {
        static $knownFor = null;
        static $known = [];

        // The same few names come up again and again, thousands of times in a large text
        if ($knownFor !== $sensitiveFields || count($known) > 1000) {
            $knownFor = $sensitiveFields;
            $known = [];
        }

        return strlen($key) > 64 ? self::matchesField($key, $sensitiveFields) : $known[$key] ??= self::matchesField($key, $sensitiveFields);
    }

    protected static function matchesField(string $key, array $sensitiveFields): bool
    {
        static $fieldWordCache = [];

        $keyWords = self::words($key);
        if ($keyWords === null) {
            return true;
        }

        $joinedKey = implode('', $keyWords);

        foreach ([...self::BUILT_IN_FIELDS, ...array_values($sensitiveFields)] as $field) {
            $fieldWords = $fieldWordCache[$field] ??= self::words((string) $field);
            if (!$fieldWords) {
                continue;
            }

            // Joined compare catches odd casing like "PassWord" for "password"
            $joinedField = implode('', $fieldWords);
            if ($joinedKey === $joinedField || $joinedKey === $joinedField . 's') {
                return true;
            }

            // Field words as a run of whole key words; a key word may be the plural (keys for key)
            for ($i = 0; $i + count($fieldWords) <= count($keyWords); $i++) {
                foreach ($fieldWords as $j => $fieldWord) {
                    if ($keyWords[$i + $j] !== $fieldWord && $keyWords[$i + $j] !== $fieldWord . 's') {
                        continue 2;
                    }
                }

                return true;
            }
        }

        return false;
    }

    /**
     * "X-XSRF-Token" -> [x, xsrf, token], "clientSecret" -> [client, secret]. Null on a regex error.
     */
    protected static function words(string $value): ?array
    {
        $value = preg_replace(['/(?<=[a-z0-9])(?=[A-Z])/', '/(?<=[A-Z])(?=[A-Z][a-z])/'], ' ', $value);
        $words = $value === null ? false : preg_split('/[^a-z0-9]+/', strtolower($value), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? null : $words;
    }
}
