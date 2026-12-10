<?php

/**
 * The codemode sandbox — the child process a script runs in. Upstream's `prelude-source.ts`
 * (what the script sees) and `worker.ts` (the bridge) in one file, because there is one process
 * instead of a worker holding a VM.
 *
 * Started by `CodemodeSandbox` as `php -n -d disable_functions=… -d open_basedir=… -d memory_limit=… child.php`,
 * so the script has no shell, no filesystem, no sockets and a bounded heap; everything it can do
 * besides compute goes over the pipe. **This file must stay self-contained**: no autoloader, no
 * `require`, because `open_basedir` forbids reaching the repository and that is the point.
 *
 * Wire, one JSON object per line. Host → child: `{"boot": {...}}` first, then `{"result": {id,
 * ok, value|error}}`. Child → host: `{"call": {id, name, args}}`, `{"global": {id, name, args}}`,
 * `{"output": {kind, text|data, mimeType}}`, `{"done": {ok, value|error, writes}}`.
 *
 * `strict_types` is deliberately off: the script is the model's, and a `1` where a `1.0` was
 * declared is not what a sandbox should refuse over.
 */

declare(ticks=1);

// `display_errors` is off on the command line already: `ini_set` is among the disabled functions,
// as it has to be, or the script could turn the sandbox off from inside.
error_reporting(E_ALL);

final class __CodemodeBridge
{
    /** @var resource */
    private static $out;

    private static int $nextId = 1;

    private static bool $finished = false;

    /** @var array<string, mixed> */
    public static array $store = [];

    /** @var array<string, mixed> */
    public static array $storeSet = [];

    /** @var list<string> */
    public static array $storeDeleted = [];

    public const int MAX_STORE_VALUE_CHARS = 256 * 1024;

    public const int MAX_STORE_TOTAL_CHARS = 1024 * 1024;

    /**
     * Output one script may produce with `text()`, `image()`, `echo` and a top-level `return`:
     * characters of text and base64 image data, and items. The host keeps every item until the
     * script ends, so without a limit a script that prints in a loop grows the host's memory
     * until it crashes; the item limit covers a loop printing empty strings. Upstream's two
     * constants, the same numbers.
     */
    public const int MAX_OUTPUT_CHARS = 16 * 1024 * 1024;

    public const int MAX_OUTPUT_ITEMS = 100_000;

    private static int $outputChars = 0;

    private static int $outputItems = 0;

    public static function init(): void
    {
        self::$out = STDOUT;
    }

    /**
     * One output item. Past the limits the script **fails**: `done()` reports the error before
     * the throw, so catching the exception does not resume output, and the host ends the script.
     */
    public static function output(string $kind, string $data, ?string $mimeType = null, bool $console = false): void
    {
        if (self::$finished) {
            return;
        }

        self::$outputChars += strlen($data);
        self::$outputItems++;

        if (self::$outputChars > self::MAX_OUTPUT_CHARS || self::$outputItems > self::MAX_OUTPUT_ITEMS) {
            $error = new LengthException(
                'script output exceeded the limit of ' . self::MAX_OUTPUT_CHARS . ' characters or ' . self::MAX_OUTPUT_ITEMS
                . ' text(), image() and echo calls. Print a summary instead, or write large data to a file with a tool.',
            );
            self::done(false, ['kind' => 'script', ...self::describeError($error)]);

            throw $error;
        }

        // `console` marks what `echo`, `print` and a warning wrote — upstream's `console.*` items —
        // so the host can set it apart from `text()`.
        self::send(['output' => $kind === 'image'
            ? ['kind' => 'image', 'data' => $data, 'mimeType' => $mimeType]
            : ['kind' => 'text', 'text' => $data, ...($console ? ['console' => true] : [])]]);
    }

    /**
     * One message to the host, a line of JSON. A value JSON cannot carry (`NAN`, `INF`) is refused
     * with the reason, as `store()` refuses one: written as it was, `json_encode()`'s `false` went
     * out as an empty line the host skips, so a call waited for an answer that never came and a
     * returned value ended the script as "the sandbox exited", neither saying why.
     */
    public static function send(array $message): void
    {
        $line = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($line === false) {
            throw new TypeError(json_last_error_msg());
        }

        fwrite(self::$out, $line . "\n");
        fflush(self::$out);
    }

    /** @var array<int, array{ok: bool, value?: mixed, error?: string}> answers that arrived for a fiber not yet asking */
    private static array $arrived = [];

    /**
     * Ask the host to run something and wait for the answer. The pipe is the only clock.
     *
     * Inside a `parallel()` arm the wait is a `Fiber::suspend()`, so the driver can send the other
     * arms' calls before any answer comes back; at the top level it reads the pipe directly.
     */
    public static function ask(string $kind, string $name, mixed $args): mixed
    {
        $id = self::$nextId++;

        try {
            self::send([$kind => ['id' => $id, 'name' => $name, 'args' => $args]]);
        } catch (TypeError $error) {
            $what = $kind === 'call' ? "the arguments of \$tools->{$name}()" : "the arguments of {$name}()";

            throw new TypeError("{$what} are not JSON-serializable: {$error->getMessage()}", 0, $error);
        }

        $result = Fiber::getCurrent() !== null && __CodemodeParallel::driving()
            ? Fiber::suspend($id)
            : self::awaitResult($id);

        if (($result['ok'] ?? false) === true) {
            return $result['value'] ?? null;
        }

        throw new __CodemodeToolError((string) ($result['error'] ?? 'tool call failed'), (string) $name);
    }

    /** Read the pipe until the answer to `$id` is there; answers to other ids are kept. */
    public static function awaitResult(int $id): array
    {
        if (isset(self::$arrived[$id])) {
            $result = self::$arrived[$id];
            unset(self::$arrived[$id]);

            return $result;
        }

        while (($line = fgets(STDIN)) !== false) {
            $message = json_decode($line, true);

            if (!is_array($message) || !isset($message['result'])) {
                continue;
            }

            $result = $message['result'];
            $for = (int) ($result['id'] ?? 0);

            if ($for === $id) {
                return $result;
            }

            self::$arrived[$for] = $result;
        }

        // The host went away: nothing can ever answer, so stop here.
        exit(0);
    }

    /** The next answer to arrive, whoever it is for. */
    public static function nextResult(): ?array
    {
        if (self::$arrived !== []) {
            $id = array_key_first(self::$arrived);
            $result = self::$arrived[$id];
            unset(self::$arrived[$id]);

            return $result;
        }

        while (($line = fgets(STDIN)) !== false) {
            $message = json_decode($line, true);

            if (is_array($message) && isset($message['result'])) {
                return $message['result'];
            }
        }

        return null;
    }

    public static function done(bool $ok, mixed $payload): void
    {
        if (self::$finished) {
            return;
        }

        self::$finished = true;
        $writes = ['set' => (object) self::$storeSet, 'delete' => self::$storeDeleted];

        try {
            self::send(['done' => ['ok' => $ok, ...($ok ? ['value' => $payload] : ['error' => $payload]), 'writes' => $writes]]);
        } catch (TypeError $error) {
            if (!$ok) {
                throw $error;
            }

            // A returned value has no line of its own to name.
            $message = "the script's returned value is not JSON-serializable: {$error->getMessage()}";
            self::send(['done' => ['ok' => false, 'error' => ['kind' => 'script', 'name' => 'TypeError', 'message' => $message, 'stack' => "TypeError: {$message}"], 'writes' => $writes]]);
        }
    }

    public static function finished(): bool
    {
        return self::$finished;
    }

    public static function describeError(Throwable $error): array
    {
        $frames = self::frames($error);

        return [
            'name' => $error::class,
            'message' => $error->getMessage(),
            'stack' => $error::class . ': ' . $error->getMessage() . ' in script line ' . self::scriptLine($error) . ($frames !== '' ? "\n{$frames}" : ''),
        ];
    }

    private static function scriptLine(Throwable $error): int
    {
        // Thrown from the script itself: its file is the eval'd one. Thrown from the prelude on
        // the script's behalf (an unknown tool): the first script frame below is the line.
        if (str_contains($error->getFile(), 'eval()')) {
            return $error->getLine();
        }

        foreach ($error->getTrace() as $frame) {
            if (str_contains((string) ($frame['file'] ?? ''), 'eval()')) {
                return (int) ($frame['line'] ?? 0);
            }
        }

        return $error->getLine();
    }

    private static function frames(Throwable $error): string
    {
        $lines = [];

        foreach ($error->getTrace() as $frame) {
            $file = (string) ($frame['file'] ?? '');

            if (!str_contains($file, 'eval()')) {
                continue;
            }

            // The prelude's own frames (`__CodemodeTools->__call`, the closure the script is the
            // body of) are plumbing; a script-level `{closure}` is named as the script.
            $function = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');

            if (str_starts_with($function, '__Codemode')) {
                continue;
            }

            $function = preg_replace('/^\{closure:.*child\.php:\d+\}$/', '{script}', $function) ?? $function;
            $lines[] = "    at {$function} (script line " . ($frame['line'] ?? '?') . ')';
        }

        return implode("\n", $lines);
    }
}

/** A nested tool call that failed, was blocked, or got invalid arguments. */
final class __CodemodeToolError extends RuntimeException
{
    public function __construct(string $message, public readonly string $tool)
    {
        parent::__construct($message);
    }
}

/** Thrown by `exit_script()` to unwind the script after it already reported success. */
final class __CodemodeExit extends Exception
{
}

/**
 * What `$tools` is: every nested tool as a method, under its identifier and its raw name.
 * A call sends the arguments to the host and blocks until the result is back.
 *
 * Upstream's `guard()` proxy (pi-codemode 1.9.0): "A member that differs from exactly one member
 * only in case and punctuation is that member" — `$tools->Bash()` calls `bash`, as models trained
 * on other harnesses write it. And "models often write a namespace as a member":
 * `$tools->mcp__radius->members_list()` and `$tools->mcp->radius->members_list()` call
 * `mcp__radius__members_list` (`__CodemodeNamespace`).
 */
final class __CodemodeTools
{
    /** @var array<string, string> identifier or raw name => raw name */
    private array $names = [];

    /** @var array<string, __CodemodeNamespace|null> */
    private array $namespaces = [];

    public function __construct(array $tools)
    {
        foreach ($tools as $tool) {
            $this->names[$tool['phpName']] ??= $tool['name'];
            $this->names[$tool['name']] ??= $tool['name'];
        }
    }

    public function __call(string $name, array $arguments): mixed
    {
        return $this->__codemodeCall($this->__codemodeResolve($name) ?? throw new Error($this->__codemodeMissing($name, '')), $name, $arguments);
    }

    /** `$tools->mcp__radius`: the namespace of the tools below it, never a tool. */
    public function __get(string $name): __CodemodeNamespace
    {
        return $this->__codemodeNamespace($name) ?? throw new Error($this->__codemodeMissing($name, ''));
    }

    public function __isset(string $name): bool
    {
        return $this->__codemodeNamespace($name) !== null;
    }

    public function has(string $name): bool
    {
        return isset($this->names[$name]);
    }

    /** @internal the raw name `$name` calls: as written, or the one name it matches but for case and punctuation */
    public function __codemodeResolve(string $name, string $prefix = ''): ?string
    {
        if (isset($this->names[$prefix . $name])) {
            return $this->names[$prefix . $name];
        }

        $wanted = self::comparable($name);
        $exact = [];

        foreach ($this->__codemodeMembers($prefix) as $member => $raw) {
            if (self::comparable($member) === $wanted) {
                $exact[$raw] = true;
            }
        }

        return count($exact) === 1 ? array_key_first($exact) : null;
    }

    /** @internal */
    public function __codemodeCall(string $raw, string $name, array $arguments): mixed
    {
        $input = $arguments[0] ?? [];

        if (!is_array($input)) {
            throw new TypeError("Tool \"{$name}\" takes one array argument");
        }

        return __CodemodeBridge::ask('call', $raw, $input === [] ? new stdClass() : $input);
    }

    /**
     * @internal the tools below `$prefix` by what follows it (`members_list` for
     * `mcp__radius__members_list` below `mcp__radius__`), raw names as values
     *
     * @return array<string, string>
     */
    public function __codemodeMembers(string $prefix): array
    {
        $out = [];

        foreach ($this->names as $name => $raw) {
            if ($prefix === '' || str_starts_with($name, $prefix)) {
                $out[substr($name, strlen($prefix))] ??= $raw;
            }
        }

        return $out;
    }

    /** @internal the namespace `$prefix` names, or null when no tool is below it */
    public function __codemodeNamespace(string $prefix): ?__CodemodeNamespace
    {
        if (array_key_exists($prefix, $this->namespaces)) {
            return $this->namespaces[$prefix];
        }

        $found = null;

        foreach (array_keys($this->names) as $name) {
            if (str_starts_with($name, $prefix . '__')) {
                $found = new __CodemodeNamespace($this, $prefix);

                break;
            }
        }

        return $this->namespaces[$prefix] = $found;
    }

    /**
     * An error that says how to recover — upstream's `guard()`: "Reading any other member that does
     * not exist throws an error that names the close matches, instead of a later 'not a function'."
     * Names are compared with case and punctuation removed; failing an exact match, a name that
     * contains or is contained by what was typed; failing that, the whole list when it is short
     * enough to read. `api()` is pointed to: "it answers a namespace or a search alike".
     *
     * @internal
     */
    public function __codemodeMissing(string $name, string $prefix): string
    {
        $wanted = self::comparable($name);
        $names = $prefix === '' ? array_values(array_unique(array_values($this->names))) : array_keys($this->__codemodeMembers($prefix));
        $close = array_values(array_filter($names, static fn (string $n): bool => $wanted !== '' && (str_contains(self::comparable($n), $wanted) || str_contains($wanted, self::comparable($n)))));
        $label = '$tools->' . ($prefix === '' ? '' : str_replace('__', '->', substr($prefix, 0, -2)) . '->');
        $message = "{$label}{$name}() does not exist.";

        if ($close !== []) {
            $message .= ' Did you mean ' . implode(', ', array_map(static fn (string $n): string => "{$label}{$n}()", array_slice($close, 0, 5))) . '?';
        } elseif (count($names) <= 20) {
            $message .= ' Available: ' . implode(', ', $names) . '.';
        }

        return $message . ' api(' . json_encode($prefix . $name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ') shows the APIs it may mean. Check with $tools->has(\'name\').';
    }

    private static function comparable(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($name)) ?? '';
    }
}

/**
 * A namespace written as a member — upstream's `namespaceOf()`: "A namespace is a frozen function
 * holding the tools below it, never listed in tools; calling it, as models also do, says what to
 * call."
 */
final class __CodemodeNamespace
{
    public function __construct(private readonly __CodemodeTools $tools, private readonly string $prefix)
    {
    }

    public function __call(string $name, array $arguments): mixed
    {
        $raw = $this->tools->__codemodeResolve($name, $this->prefix . '__') ?? throw new Error($this->tools->__codemodeMissing($name, $this->prefix . '__'));

        return $this->tools->__codemodeCall($raw, $name, $arguments);
    }

    public function __get(string $name): self
    {
        return $this->tools->__codemodeNamespace($this->prefix . '__' . $name) ?? throw new Error($this->tools->__codemodeMissing($name, $this->prefix . '__'));
    }

    public function __isset(string $name): bool
    {
        return $this->tools->__codemodeNamespace($this->prefix . '__' . $name) !== null;
    }

    public function __invoke(mixed ...$arguments): never
    {
        $first = array_key_first($this->tools->__codemodeMembers($this->prefix . '__'));
        $label = '$tools->' . str_replace('__', '->', $this->prefix);

        throw new TypeError("{$label} is a namespace, not a tool: call one of its tools, {$label}->{$first}([...args]). api(\"{$this->prefix}\") shows them.");
    }
}

// ---- the helpers the script sees ------------------------------------------------------------

/** Appends a text item. Non-strings are JSON-encoded. */
function text(mixed $value): void
{
    __CodemodeBridge::output('text', __codemode_format(__codemode_lift_images($value)));
}

/**
 * Image blocks inside a value that becomes text — `text($r)`, `return [... 'shot' => $r]` — shown
 * as images, each replaced in the value by a line saying so.
 *
 * pig hands a script the pictures of a tool result (`['text' => ..., 'images' => [block, ...]]`),
 * which upstream does not: there a tool resolves to its text only. Encoded as JSON, a block is its
 * whole base64 — tens of thousands of tokens of a screenshot the model then cannot see, cut off
 * by the output limit. A script that returns or prints a picture means to show it, so it is shown.
 */
function __codemode_lift_images(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }

    // A picture is shown once, however many places it sits in: the model would pay for each copy.
    static $shown = [];

    if (($value['type'] ?? null) === 'image' && is_string($value['data'] ?? null) && is_string($value['mimeType'] ?? null)) {
        $key = md5($value['data']);
        if (!isset($shown[$key])) {
            image($value);
            $shown[$key] = true;
        }

        return "[image: {$value['mimeType']}, shown as an image]";
    }

    foreach ($value as $key => $item) {
        $value[$key] = __codemode_lift_images($item);
    }

    return $value;
}

/**
 * What `image()` accepts, as a `data:` URL: a string as it is, `['image_url' => ...]`, or an MCP
 * image block (`type`, `data`, `mimeType`) whose data is base64 or already a `data:` URL.
 */
function __codemode_image_url(mixed $value): string
{
    $expects = "image expects a non-empty image URL string, an array with image_url, or an image block ['type' => 'image', 'data' => …, 'mimeType' => …]";

    if (is_string($value)) {
        return $value;
    }

    if (!is_array($value) || array_is_list($value)) {
        throw new TypeError($expects);
    }

    if (array_key_exists('image_url', $value)) {
        if (!is_string($value['image_url'])) {
            throw new TypeError($expects);
        }

        return $value['image_url'];
    }

    if (!is_string($value['type'] ?? null)) {
        throw new TypeError($expects);
    }

    if ($value['type'] !== 'image') {
        throw new TypeError('image only accepts image blocks, got "' . $value['type'] . '"');
    }

    if (!is_string($value['data'] ?? null) || $value['data'] === '') {
        throw new TypeError('image expected image block data');
    }

    return str_starts_with(strtolower($value['data']), 'data:') ? $value['data'] : 'data:;base64,' . $value['data'];
}

/**
 * Appends an image. Upstream's `image()`: only a base64 `data:` URL is taken, the base64 is
 * checked, and the type comes from the bytes' own signature rather than the declared one —
 * a provider rejects the whole request over one bad image, and an image block is persisted
 * and resent on every later turn, so a bad one has to be refused here.
 */
function image(mixed $value): void
{
    $url = __codemode_image_url($value);

    if ($url === '') {
        throw new TypeError("image expects a non-empty image URL string, an array with image_url, or an image block ['type' => 'image', 'data' => …, 'mimeType' => …]");
    }

    $colon = strpos($url, ':');
    $scheme = $colon === false ? '' : strtolower(substr($url, 0, $colon));

    if ($scheme === 'http' || $scheme === 'https') {
        throw new TypeError('remote image URLs are not supported in tool outputs. Pass a base64 data URI instead');
    }

    $comma = strpos($url, ',');
    $header = $comma === false || $colon === false ? [] : explode(';', substr($url, $colon + 1, $comma - $colon - 1));
    $base64 = array_filter(array_slice($header, 1), static fn (string $part): bool => strtolower($part) === 'base64');

    if ($scheme !== 'data' || $comma === false || $base64 === []) {
        throw new TypeError('invalid image output. Pass a base64 data URI instead');
    }

    // Line breaks from wrapped base64 are dropped; anything else that is not base64 is refused.
    $data = preg_replace('/\s+/', '', substr($url, $comma + 1)) ?? '';

    if ($data === '' || strlen($data) % 4 !== 0 || preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $data) !== 1) {
        throw new TypeError('invalid image output. The image data is not valid base64 (truncated or corrupted?)');
    }

    // Base64 of the signatures of the formats providers accept inline: PNG, JPEG (not JPEG-LS),
    // GIF, "RIFF....WEBP". Signatures start at byte 0, so their encodings are prefixes.
    $signatures = [
        'image/png' => '#^iVBORw0KGg#',
        'image/jpeg' => '#^/9j/(?!9)#',
        'image/gif' => '#^R0lGOD[dl]h#',
        'image/webp' => '#^UklG.{8}RUJQ#',
    ];
    $head = substr($data, 0, 16);
    $mime = null;

    foreach ($signatures as $type => $pattern) {
        if (preg_match($pattern, $head) === 1) {
            $mime = $type;
            break;
        }
    }

    if ($mime === null) {
        throw new TypeError('invalid image output. The image data is not a PNG, JPEG, GIF, or WebP image');
    }

    __CodemodeBridge::output('image', $data, $mime);
}

/** Immediately ends the current script successfully (like an early return from the top level). */
function exit_script(): never
{
    __CodemodeBridge::done(true, null);

    throw new __CodemodeExit();
}

/** Stores a JSON-serializable value under a key for later codemode calls in the same session. Null deletes. */
function store(string $key, mixed $value): void
{
    if ($value === null) {
        unset(__CodemodeBridge::$store[$key], __CodemodeBridge::$storeSet[$key]);

        if (!in_array($key, __CodemodeBridge::$storeDeleted, true)) {
            __CodemodeBridge::$storeDeleted[] = $key;
        }

        return;
    }

    $json = json_encode($value, JSON_UNESCAPED_SLASHES);

    if ($json === false) {
        throw new TypeError("store(): the value for \"{$key}\" is not JSON-serializable: " . json_last_error_msg());
    }

    // What the store is for, said when the limit is hit — a model that stored an image or a
    // whole file sees why rather than a number.
    $hint = 'store() is for small state such as IDs or summaries. Show images with image(), keep large data in variables, or write it to a file with a tool.';

    if (strlen($json) > __CodemodeBridge::MAX_STORE_VALUE_CHARS) {
        throw new LengthException("store(\"{$key}\") value has " . strlen($json) . ' characters of JSON, more than the limit of ' . __CodemodeBridge::MAX_STORE_VALUE_CHARS . '. ' . $hint);
    }

    $total = strlen($json);

    foreach (__CodemodeBridge::$store as $k => $v) {
        if ($k !== $key) {
            $total += strlen((string) json_encode($v));
        }
    }

    if ($total > __CodemodeBridge::MAX_STORE_TOTAL_CHARS) {
        throw new LengthException('store is full: stored values would exceed ' . __CodemodeBridge::MAX_STORE_TOTAL_CHARS . ' characters of JSON. Delete keys with store($key, null). ' . $hint);
    }

    $decoded = json_decode($json, true);
    __CodemodeBridge::$store[$key] = $decoded;
    __CodemodeBridge::$storeSet[$key] = $decoded;
    __CodemodeBridge::$storeDeleted = array_values(array_filter(__CodemodeBridge::$storeDeleted, static fn (string $k): bool => $k !== $key));
}

/** The stored value for a key, or null. */
function load(string $key): mixed
{
    return __CodemodeBridge::$store[$key] ?? null;
}

/**
 * Look up tool APIs — upstream's `api(...)`: each argument a namespace in any spelling (its
 * signatures, or its tool names when large), a tool by name (its whole documentation),
 * `['query' => ..., 'namespace' => ..., 'limit' => ...]` (a search) or `['namespace' => ...]`.
 */
function api(mixed ...$args): string
{
    return __CodemodeBridge::ask('global', 'api', array_is_list($args) ? $args : [$args]);
}

/** The nested tools that best match the query (BM25, default limit 8), as `['name' => ..., 'description' => ...]`. */
function search_tools(string $query, array $options = []): array
{
    return __CodemodeBridge::ask('global', 'search_tools', [$query, $options]);
}

/** The description and declaration of a nested tool, or null. */
function describe_tool(string $name): ?string
{
    return __CodemodeBridge::ask('global', 'describe_tool', [$name]);
}

/**
 * A namespace of nested tools — an MCP server, say — as `['name', 'description'?,
 * 'instructions'?, 'tools' => [identifier, ...]]`, or null. The name, its identifier form, or
 * the part after its last `__` all find it.
 */
function describe_namespace(string $name): ?array
{
    return __CodemodeBridge::ask('global', 'describe_namespace', [$name]);
}

/**
 * What `$models` is — upstream's `models` namespace: the catalogue, classifiers and image
 * generation, each call answered by the host. A member that does not exist names the close
 * matches, as `$tools` does.
 */
final class __CodemodeModels
{
    private const array MEMBERS = ['getModelsOfType', 'getAvailableOfType', 'getModelOfType', 'classify', 'generateImages'];

    public function __call(string $name, array $arguments): mixed
    {
        $comparable = static fn (string $n): string => preg_replace('/[^a-z0-9]/', '', strtolower($n)) ?? '';
        $wanted = $comparable($name);
        // "The same holds for ... grouped globals (`models.Classify`)."
        $same = array_values(array_filter(self::MEMBERS, static fn (string $n): bool => $comparable($n) === $wanted));
        $name = count($same) === 1 ? $same[0] : $name;

        if (!in_array($name, self::MEMBERS, true)) {
            $close = array_values(array_filter(self::MEMBERS, static fn (string $n): bool => $wanted !== '' && (str_contains($comparable($n), $wanted) || str_contains($wanted, $comparable($n)))));
            $message = "\$models->{$name}() does not exist.";
            $message .= $close !== []
                ? ' Did you mean ' . implode(', ', array_map(static fn (string $n): string => '$models->' . $n . '()', $close)) . '?'
                : ' Available: ' . implode(', ', self::MEMBERS) . '.';

            throw new Error($message);
        }

        return __CodemodeBridge::ask('global', "models.{$name}", array_values($arguments));
    }
}

/**
 * Run several nested tool calls at once and answer their results in order — the script's
 * `Promise.all`. Each item is a closure; one that throws makes the whole call throw. The host runs
 * them concurrently (they are I/O), so three slow tools cost one slow tool.
 *
 * @param list<Closure(): mixed> $calls
 */
function parallel(array $calls): array
{
    return __codemode_parallel($calls, false);
}

/**
 * Like `parallel()`, but a failure does not stop the rest: each item is
 * `['ok' => true, 'value' => ...]` or `['ok' => false, 'error' => '...']` — `Promise.allSettled`.
 *
 * @param list<Closure(): mixed> $calls
 */
function parallel_settled(array $calls): array
{
    return __codemode_parallel($calls, true);
}

function __codemode_parallel(array $calls, bool $settled): array
{
    // Keys are kept: `parallel(['a' => fn () => …, 'b' => fn () => …])` answers `['a' => …, 'b' => …]`.
    // `Promise.all` takes a list and has no such case; a PHP array has keys, and the first live
    // script written against this used them.
    return __CodemodeParallel::run($calls, $settled);
}

/**
 * The fan-out: every arm is a `Fiber`, started in order. An arm that calls a tool suspends with
 * the request already on the pipe; once every arm is started or finished, answers are read off
 * the pipe and each resumes the arm waiting for it. So the host sees all the calls before it has
 * answered any — which is what lets it run them at once.
 */
final class __CodemodeParallel
{
    private static int $depth = 0;

    public static function driving(): bool
    {
        return self::$depth > 0;
    }

    public static function run(array $calls, bool $settled): array
    {
        foreach ($calls as $call) {
            if (!$call instanceof Closure) {
                throw new TypeError('parallel() expects a list of closures');
            }
        }

        self::$depth++;
        /** @var array<int, Fiber> arms still running, by the id they wait for */
        $waiting = [];
        /** @var array<int, array{ok: bool, value?: mixed, error?: string}> by arm index */
        $results = [];
        /** @var array<int, int|string> request id => arm key */
        $arms = [];

        $settle = static function (int|string $index, Fiber $fiber, mixed $resumeWith) use (&$waiting, &$results, &$arms, $settled): void {
            try {
                $suspended = $resumeWith === null ? $fiber->start() : $fiber->resume($resumeWith);
            } catch (__CodemodeExit $exit) {
                throw $exit;
            } catch (Throwable $error) {
                if (!$settled) {
                    throw $error;
                }

                $results[$index] = ['ok' => false, 'error' => $error->getMessage()];

                return;
            }

            if ($fiber->isTerminated()) {
                $results[$index] = ['ok' => true, 'value' => $fiber->getReturn()];

                return;
            }

            // Suspended on a request id: remember who is waiting for it.
            $waiting[(int) $suspended] = $fiber;
            $arms[(int) $suspended] = $index;
        };

        try {
            foreach ($calls as $index => $call) {
                $settle($index, new Fiber($call), null);
            }

            while ($waiting !== []) {
                $result = __CodemodeBridge::nextResult();

                if ($result === null) {
                    exit(0);   // the host went away
                }

                $id = (int) ($result['id'] ?? 0);
                $fiber = $waiting[$id] ?? null;

                if ($fiber === null) {
                    continue;   // an answer for somebody outside this fan-out; cannot happen while we drive
                }

                $index = $arms[$id];
                unset($waiting[$id], $arms[$id]);
                $settle($index, $fiber, $result);
            }
        } finally {
            self::$depth--;
        }

        // Back in the caller's order and under the caller's keys.
        $ordered = [];

        foreach (array_keys($calls) as $key) {
            $ordered[$key] = $settled ? $results[$key] : $results[$key]['value'];
        }

        return $ordered;
    }
}

function __codemode_format(mixed $value): string
{
    if (is_string($value)) {
        return $value;
    }

    if ($value instanceof Throwable) {
        return $value::class . ': ' . $value->getMessage();
    }

    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    return $json === false ? var_export($value, true) : $json;
}

// ---- boot ------------------------------------------------------------------------------------

__CodemodeBridge::init();

$bootLine = fgets(STDIN);
$boot = is_string($bootLine) ? json_decode($bootLine, true) : null;

if (!is_array($boot) || !isset($boot['boot'])) {
    __CodemodeBridge::send(['done' => ['ok' => false, 'error' => ['kind' => 'sandbox', 'message' => 'no boot message'], 'writes' => ['set' => new stdClass(), 'delete' => []]]]);
    exit(1);
}

$boot = $boot['boot'];
__CodemodeBridge::$store = is_array($boot['store'] ?? null) ? $boot['store'] : [];
$tools = new __CodemodeTools(is_array($boot['tools'] ?? null) ? $boot['tools'] : []);

define('ALL_TOOLS', array_map(
    static fn (array $tool): array => ['name' => $tool['phpName'], 'description' => (string) ($tool['description'] ?? '')],
    is_array($boot['tools'] ?? null) ? $boot['tools'] : [],
));

// Output that is not ours — an `echo`, a warning — is output too, as `console.log` is upstream,
// and is marked as such.
ob_start(static function (string $buffer): string {
    if ($buffer !== '') {
        // Over the output limit `output()` has already reported the failure and the host is
        // ending the script; an exception out of an output handler is not something PHP
        // promises to carry, so it stops here and the kill does the rest.
        try {
            __CodemodeBridge::output('text', rtrim($buffer, "\n"), null, true);
        } catch (LengthException) {
        }
    }

    return '';
}, 1);

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return true;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

register_shutdown_function(static function (): void {
    $error = error_get_last();

    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) && !__CodemodeBridge::finished()) {
        $message = $error['message'];
        $kind = str_contains($message, 'Allowed memory size') ? 'memory' : 'script';
        __CodemodeBridge::done(false, ['kind' => $kind, 'name' => 'Error', 'message' => $message, 'stack' => "Error: {$message} in script line {$error['line']}"]);
    }

    while (ob_get_level() > 0) {
        ob_end_flush();
    }
});

$code = (string) ($boot['code'] ?? '');
// The script is the body of a function: `return` works at the top level, and `$tools` and
// `$models` are in scope.
$body = preg_replace('/^\s*<\?php\s*/', '', $code) ?? $code;

try {
    $run = eval('return static function ($tools, $models) { ' . $body . "\n};");
    $value = __codemode_lift_images($run($tools, new __CodemodeModels()));
    ob_get_level() > 0 && ob_flush();
    __CodemodeBridge::done(true, $value);
} catch (__CodemodeExit) {
    ob_get_level() > 0 && ob_flush();
    // Already reported.
} catch (Throwable $error) {
    ob_get_level() > 0 && ob_flush();
    __CodemodeBridge::done(false, ['kind' => 'script', ...__CodemodeBridge::describeError($error)]);
}

exit(0);
