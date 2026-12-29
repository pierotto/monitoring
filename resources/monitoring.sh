#!/usr/bin/env bash
#
# Runs the checks of all applications and reports the result to a cron monitor in Sentry.
# Installation is described in README.md of pierotto/monitoring.

set -u

config_dir="${MONITORING_CONFIG_DIR:-/etc/monitoring}"
time_limit="${MONITORING_TIME_LIMIT:-60}"
php="${MONITORING_PHP:-php}"

# An older file was left behind by a deploy that failed. The same number is in MaintenanceFile.php.
maintenance_limit=900

applications_file="$config_dir/applications"
monitor_url_file="$config_dir/monitor-url"

complain() {
    printf '%s\n' "$*" >&2
}

# A file from the future or of an unknown age must not silence the checks, nor a directory, which changes all the time.
is_in_maintenance() {
    local file="$1" changed_at now age

    [[ -f "$file" ]] || return 1
    changed_at="$(stat --dereference --format=%Y -- "$file" 2>/dev/null)" || return 1
    printf -v now '%(%s)T' -1
    age=$((now - changed_at))

    ((age >= 0 && age < maintenance_limit))
}

run_application() {
    local directory="$1" maintenance_file="$2" log exit_code

    if is_in_maintenance "$maintenance_file"; then
        return 0
    fi

    if log="$(mktemp)"; then
        exec 8>"$log"
    else
        log=''
        exec 8>&1
    fi

    (
        cd -- "$directory" || exit 1
        export MONITORING_MAINTENANCE_FILE="$maintenance_file"
        exec timeout --kill-after=10 "$time_limit" "$php" bin/console monitoring:check --no-interaction
    ) </dev/null >&8 2>&1 8>&- 9<&-
    exit_code=$?
    exec 8>&-

    # A deploy may have started meanwhile and broken the console itself.
    if ((exit_code != 0)) && is_in_maintenance "$maintenance_file"; then
        exit_code=0
    fi

    if [[ -n "$log" ]]; then
        if ((exit_code != 0)); then
            cat -- "$log"
            printf '\n'
        fi
        rm -f -- "$log"
    fi

    case "$exit_code" in
        0) return 0 ;;
        124) complain "$directory: the checks did not finish in $time_limit s, their output ends with the one that was running" ;;
        137) complain "$directory: the checks were killed, for memory or because they ignored the limit of $time_limit s" ;;
        *) complain "$directory: the checks ended with the code $exit_code" ;;
    esac

    return 1
}

run_all() {
    local line directory maintenance_file status=0 count=0
    local -a lines=()

    mapfile -t lines <"$applications_file" || return 1

    for line in "${lines[@]}"; do
        line="${line%$'\r'}"
        if [[ "$line" =~ ^[[:space:]]*(#|$) ]]; then
            continue
        fi

        count=$((count + 1))
        directory="$line"
        maintenance_file=''
        if [[ "$line" =~ ^(.*[^[:space:]])[[:space:]]+\|[[:space:]]+(.*[^[:space:]])[[:space:]]*$ ]]; then
            directory="${BASH_REMATCH[1]}"
            maintenance_file="$directory/${BASH_REMATCH[2]}"
        fi
        run_application "$directory" "$maintenance_file" || status=1
    done

    if ((count == 0)); then
        complain "$applications_file: no application"
        return 1
    fi

    return "$status"
}

# The address is a secret: it goes neither to an argument, which other users see, nor to the output.
report() {
    local status="$1" url='' exit_code

    if [[ -r "$monitor_url_file" ]]; then
        read -r url <"$monitor_url_file"
        url="${url%$'\r'}"
    fi

    if [[ ! "$url" =~ ^https://[^[:space:]\"\\?#]+$ ]]; then
        complain "$monitor_url_file: not an https address without parameters"
        return 1
    fi

    printf 'url = "%s?status=%s"\n' "$url" "$status" |
        curl --config - --silent --fail --output /dev/null --connect-timeout 5 --max-time 10 2>/dev/null 9<&-
    exit_code=$?

    if ((exit_code != 0)); then
        complain "The report to Sentry failed, curl ended with the code $exit_code"
        return 1
    fi
}

main() {
    local status=ok

    # Locks the directory itself, so there is no lock file to create or to leave behind.
    if ! exec 9<"$config_dir"; then
        exit 1
    fi
    if ! flock --nonblock 9; then
        complain 'The previous run has not finished, this one is skipped'
        exit 1
    fi

    run_all || status=error
    report "$status" || exit 1

    [[ "$status" == ok ]]
}

main "$@"
exit
