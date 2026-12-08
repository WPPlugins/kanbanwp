# KanbanWP MCP Server

KanbanWP exposes a [Model Context Protocol](https://modelcontextprotocol.io/) server over HTTP (JSON-RPC 2.0), so AI agents — Claude, Cursor, Codex, and any MCP-compatible client — can list boards, read tasks, create tasks, move cards, and add comments directly.

## Endpoint

```
POST https://{your-site}/wp-json/kanbanwp/v1/mcp
Content-Type: application/json
Authorization: Bearer <mcp-token>
```

`GET` on the endpoint returns `405 Method Not Allowed` (with an `Allow: POST` header).

## Setup

1. In WordPress admin go to **KanbanWP → Settings → MCP**.
2. Enable MCP and generate/copy the **MCP token**.
3. Treat the token like an admin API key: it grants full read/write access to every board. Anyone holding it can create, update, and move tasks. Rotate it immediately if it leaks.

### Authentication

Send the token as a bearer token:

```
Authorization: Bearer abc123...
```

Clients that cannot set HTTP headers (some browser-based connectors) may pass it inside the JSON-RPC payload instead:

```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "method": "tools/list",
  "params": { "auth": "abc123..." }
}
```

### Agent identity (audit log)

Every tool call is written to the KanbanWP activity log with `agent` set to `mcp:<your client name>`. Identify your agent with any of:

- HTTP header: `X-KanbanWP-Agent: MyAgent/1.0`
- `params.agent`: `"MyAgent/1.0"`
- `params._meta.client`: `"MyAgent/1.0"`

Fallback is `mcp`.

## Available tools

| Tool | Description | Required args |
|---|---|---|
| `list_boards` | List all boards | — |
| `get_board` | Board + stages + tasks | `board_id` |
| `list_tasks` | Tasks on a board | `board_id`, `stage_id?` |
| `create_task` | Create a task | `board_id`, `title`, `description?`, `stage_id?`, `priority?` (`low`/`normal`/`high`/`urgent`), `assignee_id?`, `due_date?` (`YYYY-MM-DD`) |
| `update_task` | Update task fields | `task_id`, `title?`, `description?`, `priority?`, `assignee_id?`, `due_date?` |
| `move_task` | Move a task to a stage | `task_id`, `stage_id`, `position?` |
| `add_comment` | Comment on a task | `task_id`, `content`, `author_name?` |

Tool results come back as JSON-RPC `result.content[0].text` containing a JSON string. Errors use standard JSON-RPC error objects (`-32700` parse error, `-32600` invalid request, `-32601` method not found, `-32602` invalid params, `-32603` internal error, `-32000` server/MCP disabled, `-32001` unauthorized).

`initialize` returns `protocolVersion: "2024-11-05"` and `serverInfo: { name: "kanbanwp", version: "1.0.0" }`.

## Client configuration examples

### Claude (claude.ai connectors / Claude Code MCP)

For HTTP-based MCP clients that accept a URL + header:

```json
{
  "mcpServers": {
    "kanbanwp": {
      "url": "https://example.com/wp-json/kanbanwp/v1/mcp",
      "headers": {
        "Authorization": "Bearer YOUR_MCP_TOKEN",
        "X-KanbanWP-Agent": "Claude"
      }
    }
  }
}
```

If your connector cannot set headers, add `"auth": "YOUR_MCP_TOKEN"` inside each request's `params` instead (see Authentication above).

### Cursor

Settings → MCP → Add new global MCP server:

```json
{
  "mcpServers": {
    "kanbanwp": {
      "url": "https://example.com/wp-json/kanbanwp/v1/mcp",
      "headers": {
        "Authorization": "Bearer YOUR_MCP_TOKEN",
        "X-KanbanWP-Agent": "Cursor"
      }
    }
  }
}
```

### Codex

```json
{
  "mcp_servers": {
    "kanbanwp": {
      "url": "https://example.com/wp-json/kanbanwp/v1/mcp",
      "headers": {
        "Authorization": "Bearer YOUR_MCP_TOKEN",
        "X-KanbanWP-Agent": "Codex"
      }
    }
  }
}
```

## Example session

```bash
# List tools
curl -s -X POST https://example.com/wp-json/kanbanwp/v1/mcp \
  -H 'Content-Type: application/json' \
  -H 'Authorization: Bearer YOUR_MCP_TOKEN' \
  -H 'X-KanbanWP-Agent: curl-demo' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'

# Create a task
curl -s -X POST https://example.com/wp-json/kanbanwp/v1/mcp \
  -H 'Content-Type: application/json' \
  -H 'Authorization: Bearer YOUR_MCP_TOKEN' \
  -H 'X-KanbanWP-Agent: curl-demo' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"create_task","arguments":{"board_id":1,"title":"Draft launch post","priority":"high"}}}'
```

## Notes

- There is no `delete` tool; destructive operations stay in wp-admin / WP-CLI.
- `create_task` defaults to the board's first stage when `stage_id` is omitted.
- Writes made through MCP fire the normal `kanbanwp_task_created` / `kanbanwp_task_updated` / `kanbanwp_task_moved` / `kanbanwp_comment_added` actions, so webhooks and notifications keep working.
