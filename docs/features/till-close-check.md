# Till Close Check

Admin page at `/tools/till-close-check` (System Tools > Till Close Check) that finds
till closes that went wrong, shows what happened, and puts the sales back on the
right close. The till count warns while the close it is counting is on the list.

## The fault

Each press of Close Cash on a uniCenta till should end one `CLOSEDCASH` row (set
`DATEEND`) and insert the next. `RECEIPTS.MONEY` ties every sale to a close. Three or
four times a year the till inserts the new close but keeps writing sales to the old
one. The next day's Close Cash ends the old close a second time, so it holds two
days, and the new close is left open and empty. To staff it looks as if a close has
disappeared. A second form: a second till program still running on an old close
writes some of a day's sales to a close that ended earlier.

Until this page existed the fix was SQL by hand (move receipts by date, edit
`DATEEND`).

## What is flagged

`App\Services\Cash\TillCloseCheckService` reads closes on active tills
(`tills.is_active`) from the last `LOOKBACK_YEARS` (4). A close owns the receipts
timed after its `DATESTART` up to and including its `DATEEND`.

| Kind | Rule | Fix |
|---|---|---|
| `merged` Two days in one close | `DAY_RECEIPTS` (10) or more receipts on more than one date, and at least one other close of the same till opened while it was running, the last of them still open | The close really ended when the first of those closes opened, so its `DATEEND` becomes that moment; its later receipts move to the close that was open when each was rung up; the open one gets the old `DATEEND` |
| `stale` Sales on a finished close | `STALE_RECEIPTS` (5) or more receipts timed after their close's `DATEEND` | Each moves to the close that was open at that time. No close times change |
| `dates` Dates out of order | `DATESTART` later than `DATEEND` (left by a hand fix) | Its `DATESTART` becomes the previous close's `DATEEND`; a neighbour that still spans it starts when it ended. No receipts move |
| `noclose` Close Cash not pressed | Two full days in one close and no spare close | None. Flagged so it is known; **Mark as checked** takes it off the list |

The close left open may be the till's newest (seen 2026-12-20: Friday closed properly, Saturday ran on its own close, on Sunday the till sold on Friday's close again). A close that opened before the flagged one ended is never the one in normal use, because a normal close starts exactly when the one before it ends. A till count on the flagged close moves to the open close only if it was counted after that close opened.

Why these numbers: on the live data, 2,288 of 2,295 closes since 2023 had fewer
than 10 receipts on their second date (a few sales after closing time); the other 7
were all real. One or two receipts timed just after a close are normal.

Receipts are split by time, not by date, so sales rung up after Close Cash on the
same evening go to the next close, as the till would have done.

A problem's signature is `kind:MONEY` of the close it was found on. Detection takes
about a second on the live database (one grouped query over `RECEIPTS` on the
`DATENEW` index, deliberately not joined to `CLOSEDCASH`), so the result is cached
for five minutes for the till count and the dashboard. The page itself always reads
fresh, and every write clears the cache.

## The fix

`App\Services\Cash\TillCloseFixService` is the only code that changes
`RECEIPTS.MONEY` or a `CLOSEDCASH` date, and the only writer of `till_close_fixes`.

- `apply()` reads the problem fresh and performs its `ops` inside a POS transaction.
  A close time is only changed if it still holds the value the proposal was built
  from; otherwise nothing is written.
- Every row changed is stored in `till_close_fixes.changes`: the receipt ids moved,
  each close column with its old and new value, and each till count as it was.
- `undo()` puts exactly those rows back, with the same guard on close times.
- `markChecked()` records a `checked` row; undoing it puts the problem back on the list.

### Till counts

Counts hang off `cash_reconciliations.closed_cash_id`. When receipts move, each
count on the closes involved gets its close's till totals again
(`TillCountService::posTotals`) and a fresh variance (`recalculate`). For a merged
close, a count made after the spare close opened is a count of the later day and
is moved to that close. Undo restores the rows as they were. A
dates-only fix leaves counts alone.

## Warnings

- **Till count** (`shop/partials/till-count.blade.php`, Shop and office):
  `TillCountPage` adds `closeWarning` from `TillCloseCheckService::warningFor()`,
  set when the close being counted (or the till's open close) is in a problem that
  is not marked as checked. `dates` problems give no warning, since totals are
  right. Admins also get a link to the page. The call never throws.
- **Dashboard**: admins see a red line with the number of closes that need a look.

## Diagnostics

The page always shows **What the till recorded** for ten days (up to today, or a date
picked there): each day's sales with the close they went on, and every close that
started, ended or took a sale in those days. It covers every host, not only
registered tills, so sales that went on another till name or on a close nothing
flags are still visible. The same is given as plain text with a Copy button
(`TillCloseCheckService::diagnostics()`). A problem's timeline also draws, in grey,
the till's other closes that ran alongside the flagged one.

## Limits

- A day where Close Cash was never pressed cannot be split here (it would need a new
  close and renumbering). Decided 2026-12-20: revisit if it happens again.
- If the till program is still running on the old close, sales keep landing there
  after a fix. They show as a new problem; the page says so when the last misplaced
  sale is under three hours old.
- `NOSALES` on the closes is not touched.

## Files

| File | Purpose |
|---|---|
| `app/Services/Cash/TillCloseCheckService.php` | Detection, description (timeline, totals, writes), warning, recent closes |
| `app/Services/Cash/TillCloseFixService.php` | Apply, undo, mark as checked |
| `app/Http/Controllers/TillCloseCheckController.php` | Page and actions (role `admin`) |
| `resources/views/tools/till-close-check.blade.php` | The page |
| `app/Models/TillCloseFix.php`, migration `2026_12_20_000002` | Fix log |
| `tests/Feature/Cash/TillCloseCheckTest.php` | Tests |
