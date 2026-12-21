# Scheduler

> `Fern\Core\Services\Scheduler\Scheduler` and `Task`: recurring WP-Cron events in one call

## Overview

`Scheduler` wraps WP-Cron. `Scheduler::schedule()` takes a task name, an interval string such as `'every_15_minutes'` or `'daily'`, and a callback. It registers the interval with WordPress when it is not a built-in one, schedules the event once (and again only when its interval changes), attaches the callback to the event, and returns a `Task` that tells when the task runs next. Call it on every request: WordPress needs the callback and the interval each time cron runs. WP-Cron runs due events when a request spawns `wp-cron.php` (or a system cron calls it), so a task runs at the first such request after its time, not at the exact second.

## Quick start

```php
<?php
// src/App/_cron.php
declare(strict_types=1);

use App\Services\Stock;
use Fern\Core\Logger\Logger;
use Fern\Core\Services\Scheduler\Scheduler;

// Every 15 minutes: sync the stock.
Scheduler::schedule('shop_sync_stock', 'every_15_minutes', function (): void {
    $count = Stock::sync();
    Logger::info('Stock synced', ['products' => $count]);
});

// Every day: purge the carts older than 30 days. 30 is passed to the callback.
Scheduler::schedule('shop_purge_carts', 'daily', [Stock::class, 'purgeCarts'], [30]);
```

---

## Intervals

The interval is a string. `Scheduler` accepts two kinds:

| Interval | Seconds | Registered by |
|---|---|---|
| `hourly` | 3600 | WordPress |
| `twicedaily` | 43200 | WordPress |
| `daily` | 86400 | WordPress |
| `weekly` | 604800 | WordPress |
| `every_<N>_seconds` | N | `Scheduler` |
| `every_<N>_minutes` | N × 60 | `Scheduler` |
| `every_<N>_hours` | N × 3600 | `Scheduler` |
| `every_<N>_days` | N × 86400 | `Scheduler` |

- `N` is an integer of 1 or more. The unit is always plural: `every_1_hours`, not `every_1_hour`.
- For an `every_*` string, `Scheduler` adds a `cron_schedules` filter (priority 25) that declares a schedule named after the string itself, with the interval in seconds and the label `Every 15 minutes`.
- Any other string throws a `SchedulerParsingError`, including the name of a schedule another plugin registered (`'fifteen_minutes'`). Use `every_15_minutes` instead.
- WP-Cron cannot run more often than requests arrive. `every_30_seconds` runs at most once per request that spawns cron, and WordPress spawns cron at most once a minute (`WP_CRON_LOCK_TIMEOUT`).

---

## Scheduler

### Methods

#### `Scheduler::schedule(string $taskName, string $interval, $callback, array $args = [], int $startAt = -1): Task`

Schedules a recurring task and attaches its callback.

**Parameters:**
| Name | Type | Default | Description |
|---|---|---|---|
| `$taskName` | `string` | | Name of the task: the WordPress hook the event fires. Prefix it (`shop_`), it shares the namespace of all WordPress actions. |
| `$interval` | `string` | | An interval of the table above |
| `$callback` | `callable` | | Runs when the event fires, with `$args` as its arguments |
| `$args` | `array` | `[]` | Arguments of the callback. WordPress stores them with the event: the same name with other arguments is another event. |
| `$startAt` | `int` | `-1` | Unix timestamp of the first run; `-1` for now. Used only when the event is (re)scheduled. |

**Returns:** `Task` - the task, also kept in the registry of this request (`getTask()`)

**Throws:**
- `SchedulerParsingError` when the interval is not one of the table above, or too large to count in seconds;
- `InvalidArgumentException` (`Task name cannot be empty`) for an empty name.

What it does, on each call:

1. Registers the interval with WordPress (`every_*` strings only).
2. Reads the schedule of the event `$taskName` with `$args` (`wp_get_schedule()`). If it exists with another interval, it clears it (`wp_clear_scheduled_hook()`).
3. If no event is left, it schedules one (`wp_schedule_event($startAt, $interval, $taskName, $args)`). If the event already has this interval, it writes nothing: calling `schedule()` on every request costs no database write.
4. Attaches `$callback` to the `$taskName` action (priority 10).

**Example:**
```php
use App\Services\Reports;

// First run tomorrow at 3:00 in the site's timezone, then every day.
$task = Scheduler::schedule(
    'shop_daily_report',
    'daily',
    [Reports::class, 'sendDaily'],
    ['sales@example.com'],
    (new \DateTimeImmutable('tomorrow 03:00', wp_timezone()))->getTimestamp(),
);
```

---

#### `Scheduler::unschedule(string $taskName, int $when = -1): bool`

Removes the next run of a task, which stops a recurring task. On success it also removes every callback of the `$taskName` action (`remove_all_actions()`) and drops the task from the registry.

**Parameters:**
| Name | Type | Default | Description |
|---|---|---|---|
| `$taskName` | `string` | | Name of the task |
| `$when` | `int` | `-1` | Timestamp of the run to remove; `-1` for the next one (`wp_next_scheduled()`) |

**Returns:** `bool` - `true` when an event was removed, `false` when none was scheduled

**Throws:** `InvalidArgumentException` (`Task name must be a non-empty string`) for an empty name

The event is looked up with the arguments of the task scheduled in this request, or `[]` when `schedule()` did not run for it in this request. For a task with arguments that is no longer scheduled in the code, call `wp_clear_scheduled_hook('shop_purge_carts', [30])` instead.

**Example:**
```php
// The task is retired: remove its Scheduler::schedule() call, and run this once.
Scheduler::unschedule('shop_sync_stock');
```

Run it once, from a deploy script or `wp eval`, then delete the line. A `schedule()` call still in the code schedules the task again on the next request.

---

#### `Scheduler::getTask(string $taskName): ?Task`

The task that `schedule()` registered under this name in this request, `null` otherwise. The registry lives in memory: it knows only the tasks scheduled since the request started.

```php
$next = Scheduler::getTask('shop_sync_stock')?->getNextRun();
```

---

#### `Scheduler::getTasks(): array`

**Returns:** `array<string, Task>` - the tasks scheduled in this request, by name

```php
foreach (Scheduler::getTasks() as $name => $task) {
    $rows[] = [$name, $task->getInterval(), $task->isScheduled()];
}
```

---

#### `Scheduler::getSchedules(): array`

**Returns:** `array<string, array{interval: int, display: string}>` - every schedule WordPress knows (`wp_get_schedules()`), including the `every_*` ones registered in this request

---

#### `Scheduler::createSchedule(string $str): void`

Registers an `every_*` interval with WordPress without scheduling anything. `schedule()` calls it; call it yourself only to use the interval with `wp_schedule_event()` directly. A built-in name returns without doing anything.

**Throws:** `SchedulerParsingError`

```php
Scheduler::createSchedule('every_6_hours');
```

---

## Task

`Fern\Core\Services\Scheduler\Task` describes one scheduled task. `Scheduler::schedule()` creates it; its constructor is public, but a `Task` you build yourself is not scheduled.

- `new Task(string $name, string $interval, mixed $callback, array $args = [], int $startAt = -1)`
- `Task::getByName(string $name): ?Task` - the same as `Scheduler::getTask()`
- `$task->getName(): string`
- `$task->getInterval(): string` - `'every_15_minutes'`
- `$task->getCallback(): mixed`
- `$task->getArgs(): array`
- `$task->getStartAt(): int` - the `$startAt` given to `schedule()`, or the time of that call
- `$task->runNow(bool $unschedule = false): void`
- `$task->isScheduled(): bool`
- `$task->getNextRun(): int|false`

#### `runNow(bool $unschedule = false): void`

Calls the callback now, in this request, with the task's arguments. This is not a cron run: `wp_doing_cron()` is `false`. A callback that is not callable is skipped silently. With `$unschedule = true`, it then calls `Scheduler::unschedule()` for the task.

```php
use Fern\Core\Services\Scheduler\Task;

// An admin button "Sync now"
Task::getByName('shop_sync_stock')?->runNow();
```

#### `isScheduled(): bool` and `getNextRun(): int|false`

`getNextRun()` asks WordPress for the timestamp of the next run of this name and these arguments (`wp_next_scheduled()`), `false` when none. `isScheduled()` is `getNextRun() !== false`.

```php
$task = Scheduler::getTask('shop_sync_stock');

if ($task !== null && $task->isScheduled()) {
    $label = wp_date('H:i', (int) $task->getNextRun());
}
```

`getStartAt()` returns what this request passed to `schedule()` (or the time of the call), not the first run WordPress stored. Use `getNextRun()` for the real schedule.

---

## Errors

| Exception | Thrown by | When |
|---|---|---|
| `Fern\Core\Errors\SchedulerParsingError` (extends `Exception`) | `schedule()`, `createSchedule()` | The interval is not `hourly`, `twicedaily`, `daily`, `weekly` or `every_<N>_<seconds\|minutes\|hours\|days>` with N ≥ 1, or N × unit exceeds `PHP_INT_MAX` |
| `InvalidArgumentException` | `schedule()`, `unschedule()` | Empty task name |

`schedule()` parses the interval before it checks the name.

---

## Hooks and configuration

`Scheduler` applies no `fern:*` hook and reads no config key. It uses WordPress's `cron_schedules` filter (priority 25) for the `every_*` intervals, and the action named after each task.

---

## Pitfalls

- **Call `schedule()` on every request**, in an `App/_*.php` file or `App::boot()`. A `schedule()` inside a controller runs only on that page: when `wp-cron.php` fires the event, no callback is attached and nothing happens.
- **Changing `$startAt` does nothing** while the event exists with the same interval. Unschedule it first.
- **One name, one set of arguments.** The registry keeps one task per name; two `schedule()` calls with one name and different `$args` create two WordPress events and attach both callbacks to the same action, so each event runs both.
- **Removing the `schedule()` call does not remove the event.** It stays in WP-Cron and keeps firing, with no callback, at its saved interval. Run `unschedule()` once.
- **An exception in the callback** stops that cron run for the other events after it in the same request. Catch and log inside long tasks.
- **`DISABLE_WP_CRON`**: with it, nothing runs unless a system cron calls `wp-cron.php` or `wp cron event run --due-now`.

---

## See also

- [Logger](./logger.md) - log what a task did
- [WordPress Integration](./wordpress.md) - Events and Filters
