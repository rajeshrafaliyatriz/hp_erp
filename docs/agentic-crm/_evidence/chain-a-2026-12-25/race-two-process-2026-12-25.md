# Two-process race check of the one-order-per-quote guard (25 Dec 2026)

Where: the LOCAL clone (MariaDB 10.4.32 on 127.0.0.1:3307, db `hp_erp_e2e`, InnoDB, REPEATABLE-READ), never a shared host. The app code was the scratch worktree of the merged chain work (`SalesDocuments::salesOrderFromQuote`).
How: `D:\dev\chain-merge\race\race.php` + `trials.sh`: for each trial a fresh copy of quote 78 (tenant 6, 3 lines), two PHP processes boot, wait for the same instant (microtime) and both call `SalesDocuments::salesOrderFromQuote`.

| Code | Trials | Result |
|---|---|---|
| the guard as built (quote row `lockForUpdate` first, then the live-order check) | 5 | every trial: one process `created`, the other `refused` naming the SAME order, exactly 1 live order |
| CONTROL: the `->lockForUpdate()` call removed on purpose | 10 | every trial: both processes `created`, 2 live orders for one quote |

The control shows the race window is real (both processes ran 100-140 ms side by side) and that the row lock is what closes it. The file was restored byte for byte (`cmp`) and the scratch tree was clean afterwards. The throwaway quotes and orders were deleted from the clone.

Not proved here: the same on MariaDB 10.1 (live) or MySQL; the HTTP route under a real web server (two browser clicks): the domain method is what both the screen and the workflow step call.
