# monitoring

Public Symfony bundle with health checks reported to Sentry. Behaviour is described in `README.md`: every change of it belongs there too.

## Rules

- The repository is public. Never mention the projects that use the package, their clients or their problems, in code, tests, commits, issues or PRs.
- The fingerprint in Sentry is `monitoring`, the `application` when it is set, and the name of the check. Changing how it or the names are built starts new issues in every application, so it is a major version.
- No check may stop the others, not even by its constructor. That is why `RunChecksUseCase` takes them from a locator.
- Reasons leave the package only through `SecretMaskerInterface`. `RequestDataMasker` of symfony-core decides which names are secret, `SecretMasker` adds only the endings that are written together. Never send an exception itself to Sentry, it carries messages and arguments nobody masked.
- State between runs goes through `ProblemHistory`. When it cannot be kept, the problem is a failure at once.
- `symfony/messenger` is optional, only `MessageCounter` uses it. A test that needs it has `#[Group('messenger')]`, CI runs the others without the package.
- `MaintenanceFile` and `resources/monitoring.sh` decide about maintenance in the same way, change them together. A file that is old, from the future or of an unknown age never silences the checks.
- `resources/monitoring.sh` never prints the address of the monitor or passes it as an argument.
- The configuration in `README.md` is loaded by `ConfigurationTest`.
- Clock, text and numbers come from `symfony-core`, do not write them again.

## Commands

CI runs the tests, PHPStan and the coding standard on every pull request, with the oldest and the newest supported Symfony, and ShellCheck. Run them locally before opening one; PHP runs in Docker only, and so does the script, macOS has no `flock` and `timeout`:

```bash
docker build -t monitoring-php .
docker run --rm -v "$PWD":/app monitoring-php composer update
docker run --rm -v "$PWD":/app monitoring-php composer test
docker run --rm -v "$PWD":/app monitoring-php composer phpstan
docker run --rm -v "$PWD":/app monitoring-php composer cs-fix
docker run --rm -v "$PWD":/app -w /app koalaman/shellcheck:stable resources/monitoring.sh
```
