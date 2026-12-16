# Codemode

The `codemode` tool lets the model write a PHP script that calls pig's other tools and runs classifier and image models. Only the script's output reaches the model, so a script can run calls in parallel and filter large results before the model sees them. It is off by default.

## Enable codemode

`codemode` is registered inactive. Name it to turn it on: for one run with `--tools +codemode`, or for every session in `defaultTools` (see [Enable codemode](/docs/latest/cli#enable-codemode)). An MCP server with `codemode` exposure also turns it on when it connects (see [Exposure](/docs/latest/mcp#exposure)).

```json
{
  "defaultTools": ["+codemode"]
}
```

## Scripts

The tool input is raw PHP source, not JSON and not a markdown code fence, with no `<?php`. It runs as the body of a function in a fresh child `php` process, so a top-level `return` works and `$tools` is in scope. The sandbox has no shell, file system, network or `include` (`disable_functions` and `open_basedir` enforce it); string, array, math, JSON, regex and date functions work, and scripts reach everything else through tools.

Use a PHP nowdoc (`<<<'TEXT'`, the literal content, then `TEXT`) for command or edit text that must stay unchanged. If you write `<<'TEXT'` by mistake, codemode points out the missing `<` alongside PHP's parse error. It does not change or rerun the script.

A script may start with an options line. It must be the first line; an options line anywhere else fails the call before the script runs.

```php
// @options: {"max_output_tokens": 2000, "timeout_ms": 60000}
```

- `max_output_tokens` (default 10000) limits the output. Longer output keeps its start and end, and the full text is written to a temp file whose path is included in the result.
- `timeout_ms` is a hard deadline for the whole script, including any wait for a free worker. It is unset by default; image generation can take minutes, so do not set a short deadline for a script that generates images.

A script has a 256 MB memory limit and may output at most 16 MiB, or 100,000 items. Scripts cannot start other `codemode` scripts.

The result starts with `Script completed` or `Script failed`, the wall time, and the output. Text and image items appear in order; when there is more than one text item, each starts with a `==> text N/M <==` line, and `echo` output follows in one `<console_output>` block. A failed script keeps its partial output, followed by `Script error:` and the error. Tool calls are real: calls made before a failure are not undone. Calls still running when the script ends are cancelled.

## Globals

| Global | Purpose |
|---|---|
| `$tools->name([...])` | Call a tool. See [Call tools](#call-tools). |
| `text($value)` | Add a text item to the output. Strings are added as is, other values as JSON. |
| `image($value)` | Add an image to the output: a base64 `data:` URL, an `['image_url' => ...]` array, or an MCP image block such as `$result['content'][0]`. Remote URLs are not supported; PNG, JPEG, GIF and WebP are. The image is also saved to a temp file, and the result names its path before the picture. |
| `echo` / `print` | Like `text()`. |
| `return $value` | A top-level `return` adds the value like `text()`. |
| `exit_script()` | End the script successfully. PHP's `exit` would end the sandbox instead. |
| `parallel([...])` | Run the closures' calls at the same time; answers their results in order, keys kept. One that throws makes `parallel()` throw. |
| `parallel_settled([...])` | Like `parallel()`, but each result is `['ok' => true, 'value' => ...]` or `['ok' => false, 'error' => '...']`, so one failure does not stop the rest. |
| `store($key, $value)` / `load($key)` | Keep small JSON values across `codemode` calls. See [Store values](#store-values). |
| `api(...$args)` | Look up tool APIs. See [Find tools](#find-tools). |
| `ALL_TOOLS` | Every callable tool as `['name' => ..., 'description' => ...]`, including tools the prompt does not list. |
| `search_tools($query, ['limit' => 8, 'namespace' => ...])` | Rank callable tools by relevance (BM25, default limit 8). |
| `describe_tool($name)` | A tool's description and PHP declaration, or `null`. |
| `describe_namespace($name)` | A namespace of tools, such as one MCP server, or `null`. |
| `$tools->has($name)` | Whether a tool exists, for a script that probes before calling. |
| `$models` | Classifiers and image generation. See [Models](#models). |

## Call tools

Every tool the session can call is a method of `$tools`, named by its identifier: characters that are not valid in a PHP identifier become `_`, so the MCP tool `mcp__dev-radius__search` is `$tools->mcp__dev_radius__search([...])`. A name that differs from exactly one tool's only in case and punctuation calls that tool (`$tools->Bash()` is `$tools->bash()`). A namespace may be written as a member: `$tools->mcp__radius->members_list([...])` and `$tools->mcp->radius->members_list([...])` call `mcp__radius__members_list`. A tool named like a method of `$tools` (`has`) gets a trailing `_`: `$tools->has_([...])`. Each method takes one associative array with the tool's arguments.

What a call answers depends on the tool:

- A tool that answers structured content gives the script that: an MCP tool its whole `CallToolResult`, including `isError` and `structuredContent`, and `bash` its `['output' => ..., 'truncated' => ..., 'exit_code' => ...]`, also for a non-zero exit code. Its `output` is not limited to what the model sees.
- Other tools, such as `read`, `edit` and `write`, answer their text output as a string.
- A result that carries pictures — `read` on a PNG — answers `['text' => '...', 'images' => [['type' => 'image', 'data' => <base64>, 'mimeType' => 'image/png'], ...]]`. Show one with `image($r['images'][0])`.

A call that fails, is blocked, or gets invalid arguments throws an exception carrying the tool's error text. The arguments are checked against the tool's schema the way the model's own calls are, so the message names the parameter. Use `parallel_settled()` to keep the results of the calls that succeed.

Each call is a `tool_execution_*` event of its own with `parentToolCallId` set to the script's call, and its id is `<script call id>/<n>`, so a permission hook or a log sees them like the model's own calls. Scripts call the tools other tools can call: the active `direct` ones and every `codemode` or `deferred` one, active or not.

```php
[$a, $b] = parallel([
    fn () => $tools->read(['path' => 'a.txt']),
    fn () => $tools->read(['path' => 'b.txt']),
]);
return strlen($a) + strlen($b);
```

## Find tools

The `codemode` tool's description stays the same in every conversation. While the tool is active, the `codemode` section of the system prompt names the tools scripts can call and lists their namespaces, such as one MCP server, one line each. Tools with `deferred` exposure, which includes MCP tools with the default `codemode` exposure, are not named, but their namespaces are listed. Declarations are listed only within `codemode.inlineBudget` in [settings](/docs/latest/settings#tools) (estimated tokens, default 0).

While `codemode` is active, `codemode.mode` in [settings](/docs/latest/settings#tools) decides how the other tools are presented. With `on` (default) declared tools stay declared, and the descriptions of those that answer a value say how scripts call them and what the call answers. With `only` they are hidden from the model and listed in the `codemode` section instead, so the model calls them through scripts.

Scripts look up APIs with `api(...)`, which answers in PHP declarations with array shapes. Each argument is one of:

- a namespace, in any spelling (`mcp__github`, `github`, `GitHub`): its tools' signatures, or their names when they would take more than about 6,000 characters;
- a tool by name (`mcp__github__get_me`, `github.get_me`, `github->get_me`, or `get_me` for up to five tools of that name): its whole description and signature;
- `['query' => ..., 'namespace' => ..., 'limit' => ...]`: the best matches (default 6), the first two as signatures and the rest one line each;
- `['namespace' => ...]`: the namespace;
- any other string: a search for it.

Ask for everything at once: `return api('github', ['query' => 'latest release']);`. The full reference for scripts is `extensions/pig-codemode/CODEMODE.md`, which the tool's description points the model to.

## Store values

`store($key, $value)` keeps a JSON value under a string key for later `codemode` calls; storing `null` deletes the key. `load($key)` returns the value, or `null`. Writes are kept only when the script succeeds: each successful script that stores values appends a `codemode-store` custom entry to the session, so resumed sessions keep the values and each branch sees only the values written on its path.

The store is for small state such as IDs, cursors or summaries. One value may have at most 262144 characters of JSON and all values together at most 1048576. Do not store image data; show images with `image()`, which also saves them to a temp file.

## Models

`$models` reaches the model catalogue and runs non-LLM models with the session's credentials: classifiers, which answer typed questions about JSON state, and image models, which generate images. Chat models are listed but cannot be run from scripts. See [Use classifier models](/docs/latest/models#use-classifier-models).

| Method | Answers |
|---|---|
| `$models->getModelsOfType($type, $provider = null)` | Every known model of a type (`'chat'`, `'image'`, `'classifier'`), optionally for one provider, as catalogue entries. |
| `$models->getAvailableOfType($type, $provider = null)` | The models of a type whose provider has credentials. |
| `$models->getModelOfType($type, $provider, $id)` | One catalogue entry, or `null`. |
| `$models->classify($model, $context)` | Answers `$context['questions']` about `$context['state']`; the answers are in `$result['answers']` by question id. |
| `$models->generateImages($model, $context, $options = [])` | Generates images from `$context['input']`; show the blocks of `$result['output']` with `image()`. Can take minutes. |

`classify()` and `generateImages()` use only the `provider` and `id` of `$model`, so `['provider' => ..., 'id' => ...]` works as well. They do not throw on provider errors: check `$result['stopReason']` (`stop`, `error` or `aborted`) and `$result['errorMessage']`. At most four run at once per script; more wait for a free slot, so `parallel()` over many items is fine. Their usage is billed to the script's call.

The context of `classify()` is `['state' => [...], 'questions' => [id => question, ...]]`, where a question is a `choice` (one of `criteria`'s labels), a `score` on an ordered scale, or a `bool`. The context of `generateImages()` is `['input' => [block, ...]]`: the prompt as `['type' => 'text', 'text' => ...]` blocks, plus image blocks to edit or use as references. The optional third argument is `['aspectRatio' => '16:9', 'size' => '2K']`, sent to the provider unchanged.

Image and classifier models that extensions bring are listed too, such as `antigravity/gemini-3.1-flash-image` once you are signed in to Antigravity. Model ids differ between providers, so use `$models->getAvailableOfType($type)` to find the ids that work with the current credentials.

## Limits

The sandbox stops what a script may not do, and the tool calls inside it are the exception on purpose: they go through the same guards, permission hooks and events as the model's own calls. A script that writes a file, runs a command or spends quota is doing it for real.
