# E: the row lock of the two doors on the real engine (dev, 2026-12-30 07:49 UTC)

- g2g_event: InnoDB
- personal_access_tokens: InnoDB
- talent_offboarding_cases: InnoDB
- tbluser: InnoDB

Exit case 1 of organisation 3, person 98.
A: transaction open, both rows locked FOR UPDATE.
B: asked for the same case row FOR UPDATE while A holds it -> WAITED 2.06 s and was REFUSED by the lock wait timeout (1205): the row lock is real
A: rolled back (nothing was written).
B: after A let go, locked both rows in 0.026 s.

RESULT: the lock holds on this engine.
