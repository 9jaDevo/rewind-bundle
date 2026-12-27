# Changelog

Versions are git tags (`v0.1.0`), published on Packagist.

## 0.1.0 — 2026-12-27

First version.

- Records what each tool call of a Symfony AI agent or an MCP server changes through Doctrine, in the same transaction as the change.
- Undoes one call, or a whole run from the last call to the first. Refused, with the reason, if someone has worked on the same data since.
- `#[UndoWith]` for what is outside the database, `#[CannotUndo]` for what cannot be taken back.
- The undo page, the commands `rewind:list`, `rewind:undo` and `rewind:purge`, and two optional tools that let the agent undo when the user asks.
