# Changelog

Versions are git tags (`v0.1.0`), published on Packagist.

## 0.2.0-beta1 — 2026-12-29

- Plain SQL and DQL are recorded and undone too, when the query writes to one table (`UPDATE`, `DELETE`, `INSERT … VALUES`). A query that is not followed is mentioned, as before. `rewind.sql_rows` (1000) limits how many rows one query may change and still be recorded; `0` brings back the behaviour of 0.1.
- Outside a transaction, such a query now runs in one, so that the change and its undo are saved together.
- A write that starts with a comment is no longer missed.

## 0.1.0 — 2026-12-27

First version.

- Records what each tool call of a Symfony AI agent or an MCP server changes through Doctrine, in the same transaction as the change.
- Undoes one call, or a whole run from the last call to the first. Refused, with the reason, if someone has worked on the same data since.
- `#[UndoWith]` for what is outside the database, `#[CannotUndo]` for what cannot be taken back.
- The undo page, the commands `rewind:list`, `rewind:undo` and `rewind:purge`, and two optional tools that let the agent undo when the user asks.
