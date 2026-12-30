# Upgrading

## Table of contents

- [Unreleased](#unreleased)
- [To 1.4.2](#to-142)
- [To 1.4.1](#to-141)
- [To 1.4.0](#to-140)
- [To 1.3.1](#to-131)
- [To 1.3.0](#to-130)
- [To 1.2.0](#to-120)
- [To 1.1.0](#to-110)
- [To 1.0.1](#to-101)
- [To 1.0.0](#to-100)
  - [Requirements](#requirements)
  - [Adopting the kit from an in-app monitor](#adopting-the-kit-from-an-in-app-monitor)
  - [Template contract](#template-contract)
  - [Breaking changes](#breaking-changes)

## Unreleased

## To 1.4.2

From **1.4.1**:

```bash
composer update nowo-tech/messenger-monitor-kit-bundle
```

## To 1.4.1

From **1.4.0**:

```bash
composer update nowo-tech/messenger-monitor-kit-bundle
```

## To 1.4.0

From **1.3.1**:

```bash
composer update nowo-tech/messenger-monitor-kit-bundle
```

The kit now supports `zenstruck/messenger-monitor-bundle` ^0.8 next to 0.6 and 0.7. **Hosts that stay on zenstruck
0.6 or 0.7 change nothing.**

Hosts that move to zenstruck **0.8** must migrate the history table **before deploying**: 0.8 adds the columns
`message_id`, `correlation_id`, `causation_id` and `input` plus two indexes to `messenger_processed_messages`. Without
the migration every recording INSERT fails, zenstruck logs it and the history row is lost; message handling is not broken.

```bash
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
```

(with `doctrine.entity_manager` set, run them on that manager's connection, as described in
[INSTALLATION](INSTALLATION.md)).

The kit never stores raw message payloads: zenstruck 0.8 can keep the serialised message in the new `input` column
(opt-in through `zenstruck_messenger_monitor.storage.store_input` or `EnableInputStoreStamp`), and the kit removes that
data before every write, so `input` stays `NULL` whatever the zenstruck setting. See [SECURITY](SECURITY.md).

## To 1.3.1

From **1.3.0**:

```bash
composer update nowo-tech/messenger-monitor-kit-bundle
```

## To 1.3.0

From **1.2.0**:

```bash
composer update nowo-tech/messenger-monitor-kit-bundle
```

From **1.2.x**:

```bash
composer update nowo-tech/messenger-monitor-kit-bundle --with-dependencies
```

- **New requirements.** `symfony/lock` and `nowo-tech/transaction-doctrine` ^1.6 are now installed with the bundle.
  You do not need to register NowoTransactionDoctrineBundle; when it is registered, the bundle follows its
  `conflict_response.status`, template and translations.
- **The retry lock is always on.** It uses `lock.factory` (framework.lock, on by default with symfony/lock), else a
  local flock store. With several servers, point `nowo_messenger_monitor_kit.retry.lock_factory` at a factory with a
  shared store ([CONCURRENCY.md](CONCURRENCY.md#host-options)). A `retry.lock_factory` that names a missing service
  fails the container build.
- **409 on lock conflicts.** A deadlock or lock wait timeout on a bundle route answers 409 + `X-Conflict-Code`
  (`CONFLICT_001` with `Retry-After`, or `CONFLICT_002` without) instead of a 500. To answer 503 instead:

  ```yaml
  nowo_messenger_monitor_kit:
      conflict_response:
          status: 503
  ```

  To render it with your own error page, set `conflict_response.error_page: true`.
- **Exceptions of direct calls.** `FailedMessageRetrier` (`retry`, `retryAll`, `discardAll`) and `HistoryPurger` /
  `KeysetDeleter` throw a committed `Nowo\TransactionDoctrine\WriteUnit\ConcurrencyConflict` (a
  `Nowo\TransactionContract\TransientStorageFailure`) when a lock conflict stops them after a committed step; the
  database error is its previous exception. Before any committed step they throw the original error, as before.
- **Branch protection.** The required real-database check is now named
  "Databases (MySQL 8.4, MariaDB 11.4, PostgreSQL 16, DBAL 3)" / "… DBAL 4" (was "History writer on MySQL and
  PostgreSQL"). Only relevant to forks that copy the protection.

## To 1.2.0

From **1.1.0**:

```bash
composer update nowo-tech/messenger-monitor-kit-bundle
```

The bundle now accepts `zenstruck/messenger-monitor-bundle` **^0.6 || ^0.7**. Hosts on 0.6 change nothing:
`composer update nowo-tech/messenger-monitor-kit-bundle` keeps zenstruck 0.6.

If your root `composer.json` requires `zenstruck/messenger-monitor-bundle` `^0.6` directly, widen it to
`^0.6 || ^0.7` first. Otherwise `composer update … --with-dependencies` stays on 0.6.

To move to zenstruck 0.7:

```bash
composer update nowo-tech/messenger-monitor-kit-bundle zenstruck/messenger-monitor-bundle --with-dependencies
```

- zenstruck 0.7 maps `ProcessedMessage::$description` as `text` instead of `string` (`VARCHAR(255)`); the bundle
  entity (and a host entity extending zenstruck's model) inherits it. Generate and run a Doctrine migration
  (`doctrine:migrations:diff`, or `doctrine:migrations:diff --em=<name>` when `doctrine.entity_manager` is set)
  **before** restarting the Messenger workers, on the connection of the history entity
  (`doctrine.entity_manager` when set). A host entity that overrides the `description` mapping must drop the override
  or make it `text`. Under 0.6 a description over 255 characters could fail the history insert on strict databases.
- On MySQL / MariaDB the `VARCHAR(255)` → `LONGTEXT` change rebuilds (copies) the history table and blocks inserts
  while it runs: purge the history first (`nowo:messenger-monitor:purge` or a short retention) or run the migration in
  a quiet window with the workers stopped. On PostgreSQL the change is metadata-only.
- No bundle configuration change. zenstruck's new `storage.auto_stamp` option (default `true`) is untouched by the
  bundle; with `auto_stamp: false` only messages that carry a `MonitorStamp` are recorded.
- zenstruck 0.7 requires `zenstruck/collection` ^0.9 (installed with `--with-dependencies`); the bundle uses only its
  `Collection` interface.

## To 1.1.0

Standard hosts: **no configuration change**. History rows are written with DBAL instead of zenstruck's
`persist()` + `flush()`: the worker no longer flushes your default entity manager after each message.

- Audit listeners: prefer `$event->userIdentifier` over `$event->user` (deprecated, removed in 2.0).
- New optional `doctrine.entity_manager: <name>` (DDD hosts, or to keep the history off your default manager):
  declare the manager under `doctrine.orm.entity_managers` (no mappings needed; the bundle adds its own), and create
  or migrate `messenger_processed_messages` on its connection. It only applies to the bundle history entity
  (`history.bundle_entity: true` and no zenstruck `entity_class` of your own).
- A custom zenstruck `Storage` is untouched; with zenstruck's ORM storage, `save()` and `delete()` now go through
  `DbalHistoryWriter` (reads and purges still delegate).

## To 1.0.1

From **1.0.0**:

```bash
composer update nowo-tech/messenger-monitor-kit-bundle
```

The bundle now requires `nowo-tech/ui-kit-bundle` ^2.21. No configuration or code change:

```bash
composer update nowo-tech/messenger-monitor-kit-bundle nowo-tech/ui-kit-bundle --with-dependencies
```

## To 1.0.0

Initial release: there is nothing to upgrade from.

### Requirements

PHP 8.2+, Symfony 7.4 / 8.0 / 8.1, Doctrine ORM 3.3+, `zenstruck/messenger-monitor-bundle` ^0.6, UiKit ^2.20,
FormKit ^2.17. A listable failure transport for the retry pages.

### Adopting the kit from an in-app monitor

Applications that already run zenstruck with their own UI:

1. Keep the existing history entity: the kit reads `zenstruck_messenger_monitor.storage.orm.entity_class`, or drop the
   host entity and let the kit map its own (same table name `messenger_processed_messages` and columns: no data
   migration; compare the index names with `doctrine:migrations:diff`).
2. Remove the in-app storage decorator, purger, retrier, queue-depth service and admin controller; import the kit
   routes and set `web_ui.path_prefix` to the old prefix if links must survive.
3. Move the runtime switches: `settings.store: instance_settings` (section `messenger_monitor`) or the cache store;
   old database columns can be dropped once copied.
4. Replace the scheduled cron-based purge with `nowo:messenger-monitor:purge --auto` every 15 minutes and
   `retention.min_interval`.
5. Map audit logging to `MessengerMonitorActionEvent`.

### Template contract

Initial contract: see [TEMPLATES.md](TEMPLATES.md).

### Breaking changes

None (first release).
