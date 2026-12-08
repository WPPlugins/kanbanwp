# KanbanWP Hooks Reference

Complete action/filter reference for KanbanWP 1.0.0. Workstream B owns the core lifecycle actions; workstream C (AI + developer platform) owns the AI, MCP, and webhook filters; workstream D owns import/export hooks.

## Actions (fired by workstream B)

| Action | Parameters | When |
|---|---|---|
| `kanbanwp_task_created` | `$task_id` (int), `$task` (array) | After a task is created |
| `kanbanwp_task_updated` | `$task_id` (int), `$task` (array), `$changes` (array) | After a task is updated |
| `kanbanwp_task_moved` | `$task_id` (int), `$task` (array), `$old_stage_id` (int), `$new_stage_id` (int) | After a task changes stage |
| `kanbanwp_task_deleted` | `$task_id` (int), `$board_id` (int) | After a task is deleted |
| `kanbanwp_comment_added` | `$comment_id` (int), `$comment` (array) | After a comment is added |
| `kanbanwp_board_created` | `$board_id` (int) | After a board is created |

Workstream C consumes all six actions for outbound webhooks (`KanbanWP_Webhooks`).

## Filters (workstream C)

### `kanbanwp_ai_system_prompt`

Filter the system prompt used for every AI call.

```php
add_filter( 'kanbanwp_ai_system_prompt', function( $system, $args ) {
    // $args: user_id, board_id, feature, max_tokens, json, system
    return $system . "\nAlways reply in British English.";
}, 10, 2 );
```

- `$system` (string) — the system prompt assembled by the caller (may be empty).
- `$args` (array) — the `KanbanWP_AI::chat()` args.

### `kanbanwp_ai_allowed`

Override per-user AI permission. Return `true`/`false` to force the decision, or `null` to fall through to the default logic (role intersection with `ai_allowed_roles`, or plugin admin).

```php
add_filter( 'kanbanwp_ai_allowed', function( $allowed, $user_id ) {
    if ( user_can( $user_id, 'edit_posts' ) ) {
        return true;
    }
    return $allowed; // null = use default logic
}, 10, 2 );
```

### `kanbanwp_mcp_tool_result`

Filter the data returned by an MCP `tools/call` before it is serialized.

```php
add_filter( 'kanbanwp_mcp_tool_result', function( $result, $tool, $args ) {
    if ( 'list_tasks' === $tool ) {
        // e.g. strip fields your agents should never see
    }
    return $result;
}, 10, 3 );
```

- `$result` (array) — tool result data.
- `$tool` (string) — tool name (`list_boards`, `get_board`, `list_tasks`, `create_task`, `update_task`, `move_task`, `add_comment`).
- `$args` (array) — the validated tool arguments.

### `kanbanwp_webhook_payload`

Filter the outbound webhook payload before signing/delivery.

```php
add_filter( 'kanbanwp_webhook_payload', function( $payload, $event, $webhook ) {
    $payload['data']['sent_by'] = 'kanbanwp';
    return $payload;
}, 10, 3 );
```

- `$payload` (array) — `event`, `site`, `board_id`, `task_id`, `data`, `sent_at`.
- `$event` (string) — e.g. `task_created`.
- `$webhook` (object) — the webhook row object (id, board_id, url, events, active; secret is available but should never be logged).

Note: event keys use underscores (`task_created`, not `task.created`) because the webhook model runs keys through `sanitize_key()`, which strips dots.

### `kanbanwp_webhook_events`

Register custom webhook events.

```php
add_filter( 'kanbanwp_webhook_events', function( $events ) {
    $events['task_starred'] = __( 'Task starred', 'kanbanwp' );
    return $events;
} );
// then: KanbanWP_Webhooks::dispatch( 'task_starred', $board_id, $task_id, $data );
```

## Hooks owned by workstream D (documented here, implemented there)

| Hook | Type | Notes |
|---|---|---|
| `kanbanwp_form_submission` | action | Fired when a frontend form creates/updates a task (name owned by D; signature defined by D's implementation) |

## Settings keys read by workstream C

| Key | Used by |
|---|---|
| `ai_provider` | `KanbanWP_AI` — `openai`, `anthropic`, or `gemini` |
| `ai_api_key` | `KanbanWP_AI` — never exposed to clients, logs, or HTML |
| `ai_model` | `KanbanWP_AI` — override; falls back to provider default |
| `ai_monthly_token_cap` | `KanbanWP_AI::check_cap()` — `0` = unlimited |
| `ai_allowed_roles` | `KanbanWP_AI::user_allowed()` — array of role slugs |
| `mcp_enabled` | `KanbanWP_MCP` — disables the endpoint when falsy |
| `mcp_token` | `KanbanWP_MCP` — bearer token, compared with `hash_equals()` |

## Activity log conventions (workstream C)

Workstream C writes activity entries with these `agent` / `action` values:

| Agent | Action | Meaning |
|---|---|---|
| `ai` | `ai.text_to_tasks`, `ai.breakdown`, `ai.summarize`, `ai.post_outline`, `ai.post_draft`, `ai.post_seo`, `ai.board_summary`, `ai.generate_board`, `ai.command`, `ai.client_update` | AI feature used |
| `mcp:<client name>` or `mcp` | `mcp.tool_call` | MCP tool executed (`details.tool` = tool name) |
| `system` | `webhook.delivery_failed` | Outbound webhook delivery failed (`details`: `webhook_id`, `event`, `error`) |
