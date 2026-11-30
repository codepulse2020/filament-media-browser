#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
emulator_log=$(mktemp)
"${AWS_EMULATOR_BIN:-aws-emulator}" --bind 127.0.0.1 --port 0 --auth on --telemetry off --idle-timeout 120 > "$emulator_log" 2>&1 &
emulator_pid=$!

cleanup() {
    kill "$emulator_pid" 2>/dev/null || true
    wait "$emulator_pid" 2>/dev/null || true
    rm -f "$emulator_log"
}
trap cleanup EXIT

startup=''
for ((attempt = 0; attempt < 50; attempt++)); do
    startup=$(php -r '
        foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $line) {
            $record = json_decode($line, true);
            $info = $record["fields"] ?? $record;
            if (($info["message"] ?? "") === "emulator server information") {
                echo $info["endpoint_url"], "\t", $info["ca_file"], "\t", $info["health_check_url"];
                break;
            }
        }
    ' "$emulator_log")
    if [[ -n "$startup" ]] || ! kill -0 "$emulator_pid" 2>/dev/null; then
        break
    fi
    sleep 0.2
done

if [[ -z "$startup" ]]; then
    cat "$emulator_log" >&2
    exit 1
fi

IFS=$'\t' read -r endpoint ca_file health_url <<< "$startup"
curl --fail --silent --show-error --noproxy '*' --max-time 5 --cacert "$ca_file" "$health_url" > /dev/null

export MEDIA_BROWSER_S3_TEST_ENDPOINT="$endpoint"
export MEDIA_BROWSER_AWS_EMULATOR_CA="$ca_file"
export MEDIA_BROWSER_AWS_EMULATOR_CREDENTIALS="$(dirname "$ca_file")/emulator_credentials"
vendor/bin/pest "$@"
