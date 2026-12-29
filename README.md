# Monitoring

Health checks for Symfony applications. A command tries what the application depends on and reports to Sentry what stopped working:

- pages and APIs, their status and speed
- the database, its connection and speed
- failed messages and long queues of Symfony Messenger
- [checks of your own](#your-own-check), one small class each

A [script for cron](#cron) runs the command in several applications and reports the whole run to a cron monitor in Sentry, which notices even an application whose console does not start.

There are no rules in a database, no administration and no public endpoint. Notifications are up to Sentry.

## Installation

Requires PHP 8.5 and Symfony 8.1. Messenger is optional.

```bash
composer require pierotto/monitoring
```

Without Symfony Flex, add `Pierotto\SymfonyCore\SymfonyCoreBundle` and `Pierotto\Monitoring\MonitoringBundle` to `config/bundles.php`. Failures are sent by [sentry/sentry-symfony](https://github.com/getsentry/sentry-symfony), which needs its own configuration.

## Configuration

```yaml
# config/packages/monitoring.yaml
monitoring:
    # application: '%env(APP_NAME)%'
    # cache_pool: cache.app
    http:
        homepage: 'https://www.example.com/'
        api:
            url: 'https://api.example.com/orders'
            expected_status: 401
            timeout: 5
            slow_after: 1.5
    database:
        default: ~
    queues:
        failure_transports: [failed]
        transports:
            async: { max_messages: 100, for_minutes: 15 }
```

Configure only what the application has. Values may come from environment variables, names may not.

| Option | Meaning | Default |
|---|---|---|
| `application` | Name of the application, only for [more of them in one Sentry project](#command). | |
| `http.*.url` | Address to load. Redirects are not followed. | |
| `http.*.expected_status` | Any other status is a failure. | `200` |
| `http.*.timeout` | Seconds for the whole response, then it is a failure. | `10` |
| `http.*.slow_after` | Seconds, a slower response is a failure when it happens three times in a row. | `3` |
| `database.*.slow_after` | The same for a connection of Doctrine. The key is its name. | `1` |
| `queues.failure_transports` | Transports of Messenger where any message is a failure. | |
| `queues.transports.*` | A failure is more than `max_messages` in every run for `for_minutes`. | |
| `cache_pool` | Cache pool that remembers slow responses and long queues between runs. | `cache.app` |

- **The cache pool must last between two runs of the command**, so not APCu or an array, and the runs must be less than a day apart. Clearing it only starts the counting again. When it does not work, a slow response or a long queue is a failure at once.
- A transport has to implement `MessageCountAwareInterface`, as those for AMQP, Doctrine and Redis do. Any other one is a failure.
- Only messages that wait for a worker are counted, not the delayed ones, for example for a retry.
- Counting an AMQP queue that does not exist creates it, even with `auto_setup: false`, so a missing queue passes as an empty one.
- How long to wait for a database or a queue that does not answer is set in their own connection, for example `connect_timeout` in the DSN of AMQP.

## Command

```bash
bin/console monitoring:check
```

It ends with `0` when all checks pass, otherwise with `1`, whether Sentry works or not. It also fails when there is nothing to check. It prints the name of a check before it starts, your own by its class, so the output of a killed command ends with the check that was running. With `--quiet` it prints only failures.

An exception in one check is its failure and the others still run. Each check has one issue in Sentry, grouped by its name such as `http.homepage`. **A renamed check starts a new issue.** A check whose dependency cannot be created is reported under its class.

Applications that report to the same Sentry project would share these issues, and a failure of the second one would raise no alert. Give each of them its own `application`: it becomes a part of the grouping, of the title and the tag `monitoring.application`. An empty value is the same as none; for a variable that may be missing use `%env(default::APP_NAME)%`, otherwise the command does not start. **Setting or changing it starts new issues too.**

Passwords and tokens in URLs, DSNs and `name=value` pairs are hidden before a failure is printed or sent. Names are recognized by `RequestDataMasker` of symfony-core, `symfony_core.sentry.hidden_fields` adds yours.

## Your own check

A class that implements `CheckInterface`. It is found by its interface:

```php
use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;

final readonly class ImportDurationCheck implements CheckInterface
{
    private const int MAX_SECONDS = 60;

    public function __construct(
        private ImportRepositoryInterface $importRepository,
    ) {
    }

    public function name(): string
    {
        return 'import_duration';
    }

    public function check(): CheckResult
    {
        $seconds = $this->importRepository->averageSecondsOfLast(10);

        return $seconds <= self::MAX_SECONDS
            ? CheckResult::ok()
            : CheckResult::failed(\sprintf('The last imports took %d s on average, the limit is %d s.', $seconds, self::MAX_SECONDS));
    }
}
```

The name must be unique in the application. Do not put personal data in the reason, it goes to Sentry.

## Cron

`resources/monitoring.sh` runs the command in one application after another and then reports to Sentry once. It needs Bash, `flock`, `timeout` and `curl`, all of them in Debian 13.

1. In Sentry, create a cron monitor with the schedule of the script. Its margin says how long a report may be missing before Sentry alerts.
2. Copy the script to the server, outside the applications, so that a deploy does not replace it during a run:

    ```bash
    install -m 755 vendor/pierotto/monitoring/resources/monitoring.sh /usr/local/bin/monitoring
    ```

3. Create `/etc/monitoring/applications` with one directory on each line. Lines that start with `#` are skipped.

    ```
    /var/www/shop/current
    /var/www/blog/current
    ```

    A deploy that shows a maintenance page is not an outage. When it marks the maintenance with a file, add the path of the file in the application after ` | `:

    ```
    /var/www/shop/current | public/maintenance.flag
    ```

4. Create `/etc/monitoring/monitor-url` with the address for check-ins, without parameters. It is a secret, so let only the user of the cron job read it.

    ```
    https://o0.ingest.sentry.io/api/<project id>/cron/<monitor slug>/<public key>/
    ```

5. Add the job. Run it as the user the applications run as, they share files in the cache.

    ```
    */5 * * * * www-data /usr/local/bin/monitoring
    ```

| Variable | Meaning | Default |
|---|---|---|
| `MONITORING_CONFIG_DIR` | Directory with both files. | `/etc/monitoring` |
| `MONITORING_TIME_LIMIT` | Seconds one application may take. | `60` |
| `MONITORING_PHP` | PHP to run. | `php` |

The time limit has to be longer than all timeouts of one application together. A failure is sent to Sentry right after its check, so a check that hangs does not lose the previous ones.

An application whose maintenance file changed less than 15 minutes ago is skipped, which is neither an error nor printed. An older file means that the deploy failed, so the checks run again. The command gets the path in the variable `MONITORING_MAINTENANCE_FILE` and looks at the file before each check and before it reports a failure, so a deploy that starts during the checks ends them quietly. Only one that starts and also ends within a single check, or while the console starts, may still be reported. The file must exist from the start of the deploy until the application works again.

The script prints only problems, with the whole output of the application that has them. It reports `error` when any application fails, does not finish in time or does not start. A run that would overlap with the previous one is skipped without a report.
