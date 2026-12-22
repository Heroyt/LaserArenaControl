# Console and scheduler parity (LAC-14)

Both fixtures were dumped from the application as it was before `orisai/*` was replaced by `lsr/console` and
`lsr/scheduler` (branch `upgrade/lsr-core-07`, orisai `scheduler` 2.3.0, `nette-console` 1.4.5). They are **not**
regenerated from the current code: they are the reference the replacement is compared to.

- `commands.json`: `bin/console list --format=json` of every application command (name, aliases, description, help,
  usages, arguments, options). The Symfony built-ins (`_complete`, `completion`, `help`, `list`) are left out.
- `schedule.json`: the six scheduled jobs (ids, cron expressions, timezone) and the run times the orisai scheduler
  computed in two windows around the 2027 spring DST change (`ManagedScheduler`'s own `CronExpression::isDue` check).

`ConsoleParityTest` lists the commands and jobs that intentionally differ.
