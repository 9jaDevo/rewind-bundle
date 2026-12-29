# Rewind

**An undo button for AI agents, in Symfony.**

An agent renamed the wrong customer, refunded the wrong order, deleted a record it should have kept. Rewind recorded what each tool call changed in the database, row by row, and puts it back when you ask. If someone has worked on the same data since, it refuses and says where: nobody's later work is overwritten.

It works with [Symfony AI](https://github.com/symfony/ai) agents and with the MCP servers of `symfony/mcp-bundle`. Your tools do not change.

![The undo page: each tool call, what it changed, and a button](docs/undo-page.png)

## Install

```bash
composer require acencyril/rewind-bundle
```

```php
// config/bundles.php
Acencyril\RewindBundle\RewindBundle::class => ['all' => true],
```

Rewind keeps its records in two tables of your database. They are part of your Doctrine schema, so your migrations create them:

```bash
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
```

That is all. From now on, every tool call that changes the database can be undone.

## Undo

**From a page.** Import it under your admin. It needs Twig and the Security bundle, and `ROLE_ADMIN` by default:

```yaml
# config/routes/rewind.yaml
rewind:
    resource: '@RewindBundle/config/routes.php'
    prefix: /admin/ai        # the page is /admin/ai/undo
```

The page uses the application’s locale through the `rewind` translation domain when Symfony Translation is enabled. English and French are included. Without the translator (or a matching catalogue), it stays in English. To add or override a language, place a `rewind.<locale>.yaml` catalogue in your application’s translations directory. Symfony Translation remains optional; Symfony Yaml is installed to read the catalogues in applications where translation is enabled. Recorded notes and refusal reasons are not translated.

**From the console:**

```bash
php bin/console rewind:list                        # what the agents did
php bin/console rewind:list 3f9c0a12b7de           # one call, row by row
php bin/console rewind:list --format=json          # JSON list; also works with one action id
php bin/console rewind:undo 3f9c0a12b7de --dry-run # would it work?
php bin/console rewind:undo 3f9c0a12b7de
php bin/console rewind:undo --run=8b1d44e07c55     # everything one request did, last call first
```

With `--format=json`, the list is a JSON array (empty if nothing is recorded). For one action it is an object with `id`, `tool`, `arguments`, `changes` and `notes`. Hidden arguments and row values stay hidden.

**From your code:**

```php
public function __construct(private Rewind $rewind) {}

$this->rewind->undo($id);       // throws UndoRefused, with the reason, and changes nothing
$this->rewind->undoRun($run);
```

**From the agent itself**, when the user says "no, put it back". Off by default:

```yaml
rewind:
    agent_tools: true
```

The agents then get two tools, `list_recent_changes` and `undo_change`. They only reach what was done for the signed-in user.

## What is outside the database

A refund at the bank or a booking elsewhere is not a row. Say which method takes it back:

```php
#[UndoWith('cancelRefund')]
public function refund(int $orderId, int $amount): array
{
    // … marks the order refunded, calls the bank
    return ['reference' => $reference];
}

public function cancelRefund(int $amount, array $result): void
{
    $this->bank->cancel($result['reference'], $amount);
}
```

The method gets the tool's own arguments by name, and what the tool returned as `$result`. If it throws, the database is left as it was. A wrong name fails the build of the container, not the day you need it.

Some things cannot be taken back. Say so, and whoever undoes will read it:

```php
#[CannotUndo('The email has left.')]
public function sendReminder(int $customerId): string
```

## How it works

- The rows are read, and locked, inside Doctrine's transaction before it writes, then read again just before `COMMIT`. The difference is saved **in that same transaction**: a change is never saved without its undo.
- Rows are kept as the database returned them. An undo does not go through your entities or their listeners.
- Plain SQL and DQL are followed too, with or without an entity behind the table. For a query on one table (`UPDATE`, `DELETE`, `INSERT … VALUES`), Rewind reads the rows first, with the query's own `WHERE`, and checks afterwards that it touched those rows and no more. For any other (a join, an upsert, `INSERT … SELECT`, `WITH`), it compares the tables before and after, locked meanwhile.
- Rows the database removes by itself (`ON DELETE CASCADE`), relations it empties (`SET NULL`) and many-to-many links are recorded too, when the mapping declares them.
- An undo runs in one transaction. Everything a call changed is put back, or nothing.

An undo is refused when:

- a column the agent changed has another value now;
- a row it changed was deleted, or a row it deleted exists again;
- a row it created has been edited, or something new points at it.

A column the agent did not touch can have changed: that change is kept.

## What it does not do

- **It reads 5000 rows at most to follow a plain SQL query** (`sql_rows`). A query that changes more, or a join on bigger tables, runs without being recorded, and the action says which table was written to and left as it is.
- **It only sees what goes through Doctrine's connection.** What a trigger or a stored procedure writes, or your own `PDO` object, is out of its sight. The action says so for a stored procedure and for the driver taken from Doctrine (`getNativeConnection()`).
- **One entity manager**, `default` unless you say otherwise. Writes on other connections are mentioned in the same way.
- **An undo cannot be undone.**
- What the change triggered elsewhere (a message in a queue, a file, a cache) is yours to take back, with `#[UndoWith]`.
- An undo writes to the database directly. The entities it touches are reloaded, but many-to-many collections already loaded in the same request are not.
- It does not stop an agent. For permissions, limits and human approval before a tool runs, see [Tool Guard](https://github.com/acencyril/tool-guard-bundle).

## Personal data

The two tables hold copies of your rows, before and after, password hashes and deleted people included. Protect them like the rest of the database, and forget the old ones, every day for instance:

```bash
php bin/console rewind:purge            # keeps 30 days (rewind.keep_days)
```

Columns whose name contains `password`, `secret`, `token` or `api_key` are never displayed.

## Configuration

Everything has a default.

```yaml
rewind:
    entity_manager: default
    connection: default
    role: ROLE_ADMIN                              # who may see the page and undo
    agent_tools: false
    keep_days: 30
    sql_rows: 5000                                # rows read at most to follow a plain SQL query (0: none is followed)
    ignore_tables: [messenger_messages, sessions] # neither recorded nor mentioned
    timestamp_columns: [updated_at, modified_at]  # every save touches them: never a reason to refuse
    hide_columns: [password, secret, token, api_key, apikey]
```

A run is one HTTP request, one command or one message. To group more, a whole conversation for instance: `$recorder->useRun('conversation-42')`.

Anything can be recorded, not only tools:

```php
$rewind->record('nightly import', fn () => $importer->run());
```

## Requirements

PHP 8.2, Symfony 7.3 or 8, Doctrine ORM 3, DBAL 4. The tests run on SQLite, PostgreSQL and MariaDB / MySQL.

MIT license.
