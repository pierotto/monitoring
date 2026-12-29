#!/usr/bin/env bash
#
# Runs the checks of all applications and reports the result to a cron monitor in Sentry.
# Installation is described in README.md of pierotto/monitoring.

set -u

config_dir="${MONITORING_CONFIG_DIR:-/etc/monitoring}"
time_limit="${MONITORING_TIME_LIMIT:-60}"
php="${MONITORING_PHP:-php}"

applications_file="$config_dir/applications"
monitor_url_file="$config_dir/monitor-url"

complain() {
    printf '%s\n' "$*" >&2
}

run_application() {
    local directory="$1" log exit_code

    if log="$(mktemp)"; then
        exec 8>"$log"
    else
        log=''
        exec 8>&1
    fi

    (
        cd -- "$directory" || exit 1
        exec timeout --kill-after=10 "$time_limit" "$php" bin/console monitoring:check --no-interaction
    ) </dev/null >&8 2>&1 8>&- 9<&-
    exit_code=$?
    exec 8>&-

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
    local line status=0 count=0
    local -a lines=()

    mapfile -t lines <"$applications_file" || return 1

    for line in "${lines[@]}"; do
        line="${line%$'\r'}"
        if [[ "$line" =~ ^[[:space:]]*(#|$) ]]; then
            continue
        fi

        count=$((count + 1))
        run_application "$line" || status=1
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
