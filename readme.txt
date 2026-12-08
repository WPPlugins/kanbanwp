=== KanbanWP ===
Contributors: ailegend
Tags: kanban, project management, editorial calendar, ai, tasks
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.14
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Kanban boards for WordPress with built-in AI assistance and MCP access for AI agents.

== Description ==

KanbanWP adds kanban boards to your WordPress admin. Organize content, client work, sales pipelines, bugs or any other work on boards your whole team can share.

Guides for every feature are in the [KanbanWP documentation](https://kanbanwp.com/documentation/) on [kanbanwp.com](https://kanbanwp.com/).

**Boards, stages and tasks**

* Unlimited boards with drag-and-drop stages and WIP limits
* Tasks with priorities, due dates, assignees, labels, checklists, attachments and custom fields
* Subtasks, task dependencies and recurring tasks
* Swimlanes, saved views and board templates (Editorial, Client, Sales, Bugs, Blank)
* Kanban, list, table, calendar and timeline views
* Archive, duplicate and favorite boards; organize with folders

**Built for editorial teams**

* Link cards to WordPress posts and pages
* Editorial workflow stages: Ideas → Drafting → In Review → Scheduled → Published
* Client portal with a client role that sees only what you share

**Collaboration**

* Board roles: admin, member, viewer, client
* Comments with @mentions, internal-only tasks and comments
* In-app notifications and email digests
* Activity feed on every board

**AI on your own key**

* AI features use your own API key from OpenAI, Anthropic, Google Gemini or an OpenAI-compatible service such as OpenRouter
* Per-user monthly token caps and role-based access
* Every AI call is logged, so you can see what AI costs you

**Automation and integrations**

* Outgoing webhooks for board events
* REST API, WP-CLI commands and an MCP server so AI agents can work with your boards
* WooCommerce integration: turn orders and products into tasks

= Getting started =

1. Go to **KanbanWP > Boards**, type a board name, pick a template and click **Create board**. The template adds the stages and labels.
2. Click **+ Add task** at the bottom of a stage to add a card. Click a card to open the task panel, where you set the priority, dates, assignees and labels, and add a description, checklist, attachments and comments.
3. Drag cards between stages. A task that reaches the board's last stage is marked complete.
4. Click **Manage members** in the board header to add people who already have an account on your site, as Admin, Member, Client or Viewer.
5. To let members and clients work on a board outside wp-admin, add the shortcode `[kanbanwp_board id="12"]` or the KanbanWP Board block to a page. Use your board's ID, which is in the address of the board screen.

The [Your first board](https://kanbanwp.com/documentation/getting-started/your-first-board/) guide walks through these steps with screenshots.

= Using AI =

1. Go to **KanbanWP > Settings** and open the **AI** tab.
2. Choose a provider, paste your API key, click **Test connection** and save. On the same tab you can set a monthly token cap per user and the roles that may use AI.
3. On a board, the **AI** button in the header has **Text to tasks**, which turns pasted notes or an email into tasks, and **Summarize board**.
4. In the task panel, **Break down into subtasks** suggests subtasks for you to tick, and **Summarize task** writes a short summary of the task.

**KanbanWP > AI Usage** shows the tokens each user has used this month and the recent AI calls.

The [AI providers and API keys](https://kanbanwp.com/documentation/ai/providers-and-keys/) guide covers custom providers, model names and prompt settings.

= Connecting an AI agent over MCP =

The MCP server lets an AI agent, such as Claude or Cursor, list your boards, read tasks, create and update tasks, move them between stages and add comments.

1. Go to **KanbanWP > Settings** and open the **MCP** tab.
2. Tick **Enable MCP server** and save. The server is off on new installs.
3. Copy the **MCP token**. **Regenerate token** replaces it, and the old token stops working at once.

Then add the server to your MCP client. The endpoint is your site address followed by `/wp-json/kanbanwp/v1/mcp`, and the token goes in the Authorization header. Most clients accept a configuration like this one:

    {
      "mcpServers": {
        "kanbanwp": {
          "url": "https://your-site.example/wp-json/kanbanwp/v1/mcp",
          "headers": {
            "Authorization": "Bearer YOUR_MCP_TOKEN",
            "X-KanbanWP-Agent": "Claude"
          }
        }
      }
    }

The agent gets seven tools: list_boards, get_board, list_tasks, create_task, update_task, move_task and add_comment. Every tool call is written to the board's activity feed under the name in the optional X-KanbanWP-Agent header, so you can see what each agent did.

The token gives read and write access to every board. Treat it like an administrator password, use HTTPS, and regenerate it if it may have leaked.

The [Connecting an AI agent over MCP](https://kanbanwp.com/documentation/mcp/connecting-an-agent/) guide has curl tests and a troubleshooting table.

== Installation ==

1. In your WordPress admin, go to **Plugins > Add New Plugin**, search for "KanbanWP" and click **Install Now**. You can also upload the plugin files to the `/wp-content/plugins/kanbanwp` directory.
2. Activate the plugin on the **Plugins** screen.
3. Go to **KanbanWP > Boards** and create your first board. The Getting started steps on the Description tab cover the rest.

== Frequently Asked Questions ==

= Can I import boards from the old "Kanban Boards for WordPress" plugin? =

Yes. Go to KanbanWP > Import / Export. If the old plugin's tables are still in your database, the Legacy importer finds them. Run a dry run first to see what will be created, then import. The importer creates new boards and tasks and leaves the old tables untouched.

= Can I import from Trello? =

Yes. Export your Trello board as JSON and import the file on the KanbanWP > Import / Export screen. CSV and KanbanWP JSON files can be imported there too.

= Do I need to pay for the AI features? =

No. KanbanWP uses your own API key from OpenAI, Anthropic, Google Gemini or an OpenAI-compatible service. You pay your provider directly for what you use. KanbanWP adds no markup and needs no payment gateway.

= Which AI agents can connect over MCP? =

Any MCP client that can connect to an HTTP server and send an Authorization header, such as Claude or Cursor. Clients that can't set headers can send the token in the request body as params.auth instead.

= Where is my data stored? =

All board data lives in your own WordPress database. Data leaves your site only when you turn on an AI provider, Slack or Discord notifications, or outgoing webhooks. The External services section lists what each one sends.

= Can clients see my boards? =

Yes. Add a client as a board member with the Client role, and put the board on a page with the shortcode or block. Clients see only the boards they are members of, and internal tasks and comments stay hidden from them.

== External services ==

KanbanWP works without any external service. Each service below is used only after a site admin turns it on and enters a key or URL in KanbanWP > Settings.

**AI providers**
The AI features use the one provider the admin chooses. Each time a user runs an AI action, the plugin sends the prompt, the text of the task or board it acts on, the model name and the API key to that provider. The post outline, draft and SEO tools also send the title and content of the task's linked post, but only when the user may read that post and it has no password.

* OpenAI, at https://api.openai.com/v1/chat/completions. Terms: https://openai.com/policies/terms-of-use/ Privacy: https://openai.com/policies/privacy-policy/
* Anthropic, at https://api.anthropic.com/v1/messages. Terms: https://www.anthropic.com/legal/commercial-terms Privacy: https://www.anthropic.com/legal/privacy
* Google Gemini, at https://generativelanguage.googleapis.com/, with the API key in a request header. Terms: https://ai.google.dev/gemini-api/terms Privacy: https://policies.google.com/privacy
* A custom OpenAI-compatible provider, at {base URL}/chat/completions, under that provider's own terms and privacy policy. When the base URL is on openrouter.ai, the plugin also sends the site URL and site name in the HTTP-Referer and X-Title headers. OpenRouter terms: https://openrouter.ai/terms Privacy: https://openrouter.ai/privacy

**Slack and Discord**
If you enter a Slack or Discord webhook URL, the plugin posts a short message to it when a task is created, assigned or commented on. The message holds the user's name, the task title, the board name or a comment excerpt, and a link to the task. Internal tasks and comments are never sent.
Slack terms: https://slack.com/terms-of-service Privacy: https://slack.com/trust/privacy/privacy-policy
Discord terms: https://discord.com/terms Privacy: https://discord.com/privacy

**Outgoing webhooks**
Board admins can add webhook URLs of their choice. On each selected board event, the plugin sends a JSON payload (event name, site URL, board and task IDs, the task data and a timestamp), signed with the webhook's secret, to that URL. The receiving service's own terms apply.

== Screenshots ==

1. Board view with stages and task cards.
2. Task detail panel with checklist, comments and attachments.
3. Boards list with templates, folders and favorites.
4. Settings: AI provider configuration.
5. Settings: MCP token for AI agent access.
6. Moving a card to another stage, ticking a checklist item and adding a comment.

== Changelog ==

= 1.0.14 =
* The board activity feed filters and pages in the database. People who can't see internal tasks get full pages and a correct X-WP-Total, and the feed can be paged past its first 500 entries.
* The task panel shows a task's own latest activity. Before, it read the board's newest 100 entries, so on a busy board the section could be empty. The feed takes an optional task_id.
* Webhook delivery failures in the activity feed are shown only to board admins, and those of site-wide webhooks only to plugin admins.
* Activity entries have their own internal mark (a new column, filled for existing entries on upgrade), returned as the internal field of each feed entry. A comment entry keeps the comment's own internal flag in its details. Entries written while a task was internal stay hidden from viewers and clients after the task is made public. On upgrade, this covers every existing entry of a task that is internal at that moment.
* Every REST permission check for a logged-in route calls current_user_can(). A new meta capability, kanbanwp_access, covers the routes that are not about one board (your notifications and the board list). A user with no role on the site can no longer read notifications (REST API and toolbar bell) or list boards.
* Logged-out requests get a 401 before any task, stage, label, comment or saved view is looked up, so the answer no longer shows which IDs exist.
* Deleting a single task through the REST API needs both edit and manage rights on the board, the same as a bulk delete.

= 1.0.13 =
* Deleting a single task through the REST API now needs board admin (manage) rights, the same as a bulk delete. On the board, the Delete task button was already shown only to board admins.
* The board activity feed hides entries about internal tasks from people who can't see internal tasks, also after the task is deleted. Entries about an internal task are marked internal when they are written.

= 1.0.12 =
* Board roles are now WordPress meta capabilities: kanbanwp_view_board, kanbanwp_comment_board, kanbanwp_edit_board and kanbanwp_manage_board (each takes the board ID), plus kanbanwp_view_internal. Every REST permission check uses current_user_can() with them, and so do exports, notifications and the client portal, so the map_meta_cap filter can change who may do what.
* Task, board and notification lists use fixed SQL queries with a placeholder for every value. Sorting and results are unchanged.

= 1.0.11 =
* Security: a user with no role on the site, or removed from a multisite site, loses access to every board. Deleting a user, or removing them from a multisite site, also removes their board memberships.
* Security: board webhooks record who added them, and stop (and are turned off) when that person can no longer manage the board. A board can have at most 10 webhooks and each URL once.
* Security: webhooks are sent at the end of the request, after the response on PHP-FPM, with a 3-second timeout each and a 5-second limit for all deliveries of one request.
* Security: on multisite, AI requests to local and private addresses are blocked unless the network allows them with the KANBANWP_AI_ALLOW_LOCAL_URLS constant or the kanbanwp_ai_allow_local_urls filter.
* Security: the monthly AI token cap counts the size of each request before it is sent, and parallel or timed-out requests count too. Text-to-tasks text, commands and board goals have length limits.
* Security: JSON import restores board members, assignees, watchers and comment authors only when you turn on "Restore members and authors", and lists who got which role.
* Security: tasks link only to post types that have an admin screen, and stage-to-status sync accepts only normal post statuses.
* Security: creating a task through the REST API ignores an id in the request body.
* Bulk task actions take at most 200 tasks. A bulk move skips tasks already in the target stage, so it sends no notifications for them.
* Comments can be at most 20,000 characters, and one comment notifies at most 50 mentioned people.
* Assignees are read from each task instead of a site-wide copy that was rewritten on every assignment.

= 1.0.10 =
* Listing tasks through the REST API filters, sorts and pages in the database, so a request loads only the page it returns, however large the board is. The X-WP-Total header still gives the full count.
* The MCP list_tasks tool returns one page of tasks (200 by default, up to 500) with the total count, and takes optional limit and offset arguments.
* The REST API's overdue task filter uses the site's date and leaves out completed tasks, as reports and email digests already did. The due filter also accepts nodate.

= 1.0.9 =
* Security: changing or removing a task's linked post needs the right to edit the post it is linked to now, as well as the new post. Before, a board member could unlink a post they could not edit.
* Security: deleting a task removes the link only from posts the user can edit.
* Security: changing a post's status moves its linked task only when the user can edit the task's board.
* Security: board admins who are not site administrators can add only people who are already on one of their boards, so they can't look up user names by ID. A board role can no longer demote a plugin administrator.
* Security: the MCP server is off on new installs until an administrator turns it on.
* Security: Import Drafts imports only drafts and pending posts of the listed types that the user can edit.
* Security: the AI settings Test button sends the saved API key only to the saved provider and address, and needs the KanbanWP manage capability like the rest of the settings.
* The MCP endpoint answers GET requests only while MCP is turned on.
* Uninstall with data removal also removes order links from WooCommerce's order tables.
* Tasks created from WooCommerce orders and form submissions are internal, so clients, viewers and share links don't see customer details, and they are not posted to Slack or Discord. Order tasks never change the order's status.
* Labels and watchers set on a task must belong to its board.
* Creating a board through the REST API without a description no longer raises a PHP deprecation notice.
* Marking another user's notification as read returns 404 instead of success. Nothing was changed before either.
* A post that is already linked to another task can't be linked again until it is unlinked there.
* Creating a task through the REST API with a linked post now links the post too, so one post can't end up linked to two tasks.
* A link left on a post after its task was deleted or relinked no longer stops the post from being linked or imported, and is never read as a link to another task.
* The Import Drafts list shows only drafts the user can import.
* Scheduled posts going live move their card even when WordPress cron runs during a logged-in visit.
* The board's my_role field in the REST API gives the role that applies, so it shows admin for plugin administrators.
* Re-adding the last board admin with a lower role is refused, as changing their role already was.
* KanbanWP JSON import keeps each stage's WIP limit. Before, an export and import set every limit back to 0.
* Boards made without a template (imports, duplicates, AI and WP-CLI boards) no longer show a "none" template badge, and the boards list shows "—" for them.

= 1.0.8 =
* The board stylesheet's screen-reader-text rule applies only inside the board app, so it can't restyle WordPress' own screens or a theme's.
* The MCP create_task and update_task tools accept only assignees who can view the board, as the board screen and REST API already did.

= 1.0.7 =
* Security: the board app takes its REST URL, AJAX URL and nonce only from a script WordPress prints, never from the page's markup. Before, a post with a fake board element could make the app send a viewer's REST nonce to another site.
* Bulk delete needs board admin rights however the action name is written.
* The AI post outline, draft and SEO tools use the linked post only when the user may read it and it has no password. The Gemini API key is sent in a header, not in the URL, and the custom provider sends the site URL and name only to OpenRouter.
* Assignees must be people who can see the board. Cover images must be media the user can read. Clients and viewers no longer see the IDs of internal tasks or comments in dependencies, reactions or exports.
* Duplicating a board needs the right to create boards. Board settings and stage automation keep only the keys KanbanWP uses, and clean them.
* A task can't be put in a stage from another board, through any route (REST, MCP, WP-CLI, forms, WooCommerce, post links).
* The legacy importer reads only this site's tables. JSON imports from another site leave out user assignments and memberships.
* The share link no longer lists board members. MCP no longer returns share links, and its error codes are correct.
* The toolbar bell and its update check load only for KanbanWP admins and board members. Notification links for people without wp-admin board access go to the site home (filter: kanbanwp_board_url_for_user). Emails use each recipient's language.
* Tasks from forms, WooCommerce and posts now send notifications and webhooks like other new tasks. The WooCommerce integration works with High-Performance Order Storage.
* The block-editor sidebar loads only in the post editor. The board block uses block API version 3.
* No inline JavaScript handlers or styles remain in plugin output. CSV exports guard against spreadsheet formulas. The import notice no longer shows text from the URL.
* Accessibility: the task panel and dialogs keep focus inside and return it on close, popovers are announced and take focus, every icon button and input has a name, cards and keyboard moves are announced, and label colors meet contrast.
* GET /boards returns archived boards when asked and no longer stops at 100 boards. `wp kanbanwp board list` and `task list` work, and `wp kanbanwp ai usage` takes --user-id.
* Uninstall always removes the KanbanWP capability and scheduled events, and handles every site on multisite.
* AI usage is recorded again, so the AI Usage screen shows each call and the monthly token cap applies. Before, nothing was logged and the cap never stopped a request.
* Saved views can be saved. Before, every save failed, and the filters would not have been kept.
* KanbanWP JSON and Trello files can be imported from the Import / Export screen. Before, WordPress refused the .json upload. Uploaded files are read in place and no longer copied into the uploads folder.
* WooCommerce order tasks list the order's items and total. Before, the task was made before WooCommerce saved them, so it showed no items and a total of 0.
* Labels made by AI or a CSV import get a color, so their names are readable. Labels from Trello exports keep their colors.
* Creating a stage or label without a color no longer raises a PHP deprecation notice.
* Discord messages no longer ping anyone. Before, "@everyone" in a task title, which can come from an order's billing name or a form, notified the whole Discord server. Slack and Discord each get only the fields they use.
* Multisite: deleting a site also deletes its KanbanWP tables. Before, they stayed in the database.

= 1.0.6 =
* Cron events are scheduled on init instead of plugins_loaded, so other plugins (such as WooCommerce) no longer load translations too early.
* Clients and viewers can no longer see internal tasks through the linked-post routes, report numbers, or board and stage task counts.
* Making a task internal also makes its existing subtasks internal, and a subtask of an internal task cannot be made public.

= 1.0.5 =
* A user removed from a board can no longer change or delete the saved views they made on it.
* The MCP endpoint checks its bearer token in the REST permission check.
* Admin and share-page scripts and styles load through wp_enqueue_script and wp_enqueue_style instead of inline tags.
* The import result notice shows only on the Import / Export screen, and the AI key notice only on KanbanWP screens.

= 1.0.4 =
* AI buttons on the board: "Text to tasks" and "Summarize board" in the board header, and "Break down into subtasks" and "Summarize task" in the task panel. They show for users who may use AI and can edit the board.
* Board settings in the board header turn swimlanes on. Stage options can set the linked post's status when a card enters the stage.
* Recurring tasks work again. The daily job stopped on the first due task, so no copies were made. Each run now makes one copy, using the site's time zone, and each copy's dates are one interval after the previous copy's.
* Drag and drop puts a card where you drop it, sends one move per drag, and no longer opens the task panel when you let go. Space lifts a card from the keyboard; Enter opens it.
* Board settings sent to the REST API are saved. Before, they were dropped.
* Clients and viewers no longer get emails, notices or digest lines about internal tasks and comments, and no longer see internal subtasks or activity about internal items. Subtasks of an internal task are internal.
* Linking a post needs edit rights on that post. A move into a stage mapped to a post status changes the post only when the person moving it may make that change.
* The public share token is shown only to board admins. Webhook secrets are shown once, when a webhook is added or its secret is rotated (in the API response or on the Webhooks screen). Webhooks and Slack/Discord messages can't go to private network addresses. The data export leaves out webhook secrets, Slack/Discord URLs and share tokens.
* The kanbanwp_board_created action fires. Site admins can add site-wide webhooks (All boards), which get every board's events, including "Board created". The REST API manages them at /boards/0/webhooks, and the Webhooks screen can move a webhook to another board or to All boards.
* The WooCommerce integration loads.
* Exports, reports, digests, WP-CLI, MCP and the client portal include all tasks on boards with more than 200 tasks.
* JSON and Trello imports keep due and start dates. JSON export and import keep internal and archived flags, checklists, custom fields, attachments, subtasks and dependencies. Imported attachments must be media the importing user can read.
* Duplicated boards keep archived tasks archived and point subtasks, dependencies and automation at the copy.
* Completion is recomputed when stages are added, reordered, archived or deleted, without changing the tasks' last-modified time. A task that becomes complete this way gets its last-modified time as its completion date. The last stage of a board can't be deleted.
* A task can't be made the parent of its own parent, and deleting tasks that point at each other as parents no longer hangs.
* Digests go out at the set local time and reschedule when the time changes.
* Live updates and comment times work on sites not set to UTC. An expired session refreshes the nonce and retries instead of showing a permission error.
* Unticking AI roles in settings is saved. An AI key that can't be decrypted shows a notice asking to re-enter it.
* The share link works on front-end boards. A second board on the same page shows a notice. The shortcode's view attribute sets the starting view.
* Popovers fit their content and close with Escape. Board text can be translated with the standard WordPress JavaScript translation files.
* Saving a stage's name or WIP limit no longer changes its color.
* Enter adds a subtask, custom field, dependency or linked post in the task panel, as it already did for checklist items. The subtask list stays visible after other edits in the panel.
* Custom field names keep their capitals and spaces ("Due by" was saved as "dueby").

= 1.0.3 =
* Attachments and cover images work on boards shown with the [kanbanwp_board] shortcode. The media library was not loaded on the front end. Members without permission to upload files now see a message that says so.
* Labels show on task cards and in the table view. Before, task label IDs and board label IDs had different types, so no label matched.
* The filter bar stays on one row when the theme sets inputs and selects to full width, as Bricks Builder does.
* Stage options have a color picker, so new stages can get a color and existing stage colors can be changed.
* The task count in the board header says "1 task" instead of "1 tasks".

= 1.0.2 =
* Boards created from the admin screen, duplicated, imported or made with WP-CLI now add their creator as a board admin. Before, these boards had no members, so the members button did not appear.
* Existing boards without members get their creator (or the first site administrator) as board admin on update.
* The board header shows a labelled Manage members button, including on boards with no members yet.

= 1.0.1 =
* Tasks are marked complete when they enter a board's last stage, so Reports show cycle time and tasks completed this week.
* Add, rename, reorder and delete stages, and set each stage's WIP limit, from the board screen.
* Board roles in the members menu now match the permission model: Admin, Member, Client and Viewer. Client members can comment from the client portal.
* The Linked post field in the task panel now saves.
* Task changes made through MCP now send notifications and webhooks and run stage automation. The activity log records the agent's name.
* Stage automation sent through the REST API is now saved.
* The AI API key is encrypted in the database. The JSON export no longer includes the AI API key or the MCP token.
* New default AI models: gpt-6-luna, claude-haiku-5-5 and gemini-3.6-flash.
* The board, reports, notifications and client portal now load on sites that use plain permalinks.
* The Reports page loads data when opened from the menu without a board selected.
* Board members can edit and delete their own comments.
* Database updates run automatically after a plugin update.
* Uninstall now removes all plugin options and task links in post meta.

= 1.0.0 =
* Initial release.
* Boards, stages, tasks, subtasks, labels, checklists, attachments, custom fields, dependencies and recurring tasks.
* Board templates: Editorial, Client, Sales, Bugs, Blank.
* Board roles (admin, member, viewer, client), comments with mentions, internal tasks and comments.
* In-app notifications, email digests, Slack and Discord webhooks.
* AI assistance on your own API key (OpenAI, Anthropic, Gemini) with per-user token caps and usage logging.
* Outgoing webhooks, REST API, WP-CLI commands and MCP server for AI agents.
* Client portal and WooCommerce integrations.
