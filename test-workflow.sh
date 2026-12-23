#!/usr/bin/env bash
#
# EPP-CLI integration test suite
# ===============================
# Exercises every command and option against a (test) nic.at registry: input validation,
# contacts, domains, DNSSEC, statuses, delete/restore, transfers, poll messages, withdraw,
# password change, the command history and interactive mode.
#
# Usage: ./test-workflow.sh [epp-binary]
#   epp-binary defaults to "php <repo>/bin/epp"; a PHAR or static binary can be given instead.
#
# Registrar A (main) comes from the CLI's own configuration (.env next to bin/epp, or EPP_*
# variables). Optional, to enable the corresponding sections:
#   EPP_TEST_B_USERNAME / EPP_TEST_B_PASSWORD    second registrar: transfers, poll, withdraw
#                                                (at nic.at, withdraw moves the domain to
#                                                registrar 9, so B must not be reg9)
#   EPP_TEST_PW_USERNAME / EPP_TEST_PW_PASSWORD  throwaway registrar for password:change
#                                                (the password is changed and changed back)
# Interactive tests need `expect` and `perl` and are skipped without them.
#
# Never run this against a production registry: it creates, transfers and deletes objects.

set -o pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
read -r -a EPP <<< "${1:-php $ROOT/bin/epp}"
if [ "${EPP[0]}" != "php" ] && [ -e "${EPP[0]}" ]; then
    EPP[0]="$(cd "$(dirname "${EPP[0]}")" && pwd)/$(basename "${EPP[0]}")"
fi
# The CLI reads .env from the working directory first, then from beside the binary.
# Tests run in a scratch directory, so make the repository's .env available there.

B_USER="${EPP_TEST_B_USERNAME:-}"
B_PASS="${EPP_TEST_B_PASSWORD:-}"
PW_USER="${EPP_TEST_PW_USERNAME:-}"
PW_PASS="${EPP_TEST_PW_PASSWORD:-}"

STAMP="$(date +%s)$$"
P="t${STAMP}"
AUTH="Auth!${STAMP: -8}x"
AUTH2="Auth2!${STAMP: -8}y"
REPORT_DATE="2026-01-15T10:30:00Z"
# nic.at requires method, reference and agent in a verification report (the schema has them optional).
REPORT=(--verification-report-date "$REPORT_DATE" --verification-report-method "id-document" --verification-report-reference "REF-${STAMP}" --verification-report-agent "Agent-007")
DS1="keyTag=>12345, alg=>13, digestType=>2, digest=>'4A1B2C3D4E5F60718293A4B5C6D7E8F90A1B2C3D4E5F60718293A4B5C6D7E8F9'"
DS2="keyTag=>222, alg=>8, digestType=>2, digest=>'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB'"
GLUE_V4="83.136.33.10"
GLUE_V6="2a02:850:8::6"

WORK="$(mktemp -d "${TMPDIR:-/tmp}/epp-cli-test.XXXXXX")"
HISTORY="$WORK/.epp-cli.history"
[ -f "$ROOT/.env" ] && cp "$ROOT/.env" "$WORK/.env"
cd "$WORK" || exit 1

PASS=0
FAIL=0
SKIP=0
FAILED=()
KNOWN=()
SECTION=""
OUT=""
RC=0
ENV_OVERRIDE=()
CA=()

# ---------------------------------------------------------------------------
# Output helpers
# ---------------------------------------------------------------------------
c() { printf '\033[%sm%s\033[0m\n' "$1" "$2"; }
section() { SECTION="$1"; echo; c "1;36" "━━ $1 ━━"; }
pass() { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
fail() {
    FAIL=$((FAIL + 1))
    FAILED+=("[$SECTION] $1")
    printf '  \033[31m✗ %s\033[0m\n' "$1"
    if [ -n "${2:-}" ]; then
        printf '%s\n' "$2" | grep -v '^\s*$' | head -30 | sed 's/^/      /'
    fi
}
skip() { SKIP=$((SKIP + 1)); printf '  \033[33m- %s (skipped: %s)\033[0m\n' "$1" "$2"; }
known() { KNOWN+=("[$SECTION] $1"); printf '  \033[35m! %s (known limitation)\033[0m\n' "$1"; }

# ---------------------------------------------------------------------------
# Running the CLI
# ---------------------------------------------------------------------------
# run <args...>: non-interactive run; sets OUT (stdout+stderr) and RC.
run() {
    OUT="$(env COLUMNS=250 ${ENV_OVERRIDE[@]+"${ENV_OVERRIDE[@]}"} "${EPP[@]}" "$@" -n 2>&1)"
    RC=$?
}

# with_env <VAR=value...> -- <assertion...>: run an assertion with extra environment variables.
with_env() {
    local saved=(${ENV_OVERRIDE[@]+"${ENV_OVERRIDE[@]}"}) vars=()
    while [ "$1" != "--" ]; do vars+=("$1"); shift; done
    shift
    ENV_OVERRIDE=(${saved[@]+"${saved[@]}"} "${vars[@]}")
    "$@"
    ENV_OVERRIDE=(${saved[@]+"${saved[@]}"})
}
as_b() { with_env "EPP_USERNAME=$B_USER" "EPP_PASSWORD=$B_PASS" -- "$@"; }
offline() { with_env "EPP_HOST=127.0.0.1" "EPP_PORT=9" -- "$@"; }

matches() { printf '%s\n' "$OUT" | grep -Eq -- "$1"; }

# ok <description> <args...>: exit 0 and a SUCCESS line.
ok() {
    local desc="$1"; shift
    run "$@"
    if [ "$RC" -eq 0 ] && matches '^SUCCESS'; then pass "$desc"; else fail "$desc" "$OUT"; fi
}

# err <description> <pattern> <args...>: the command fails (exit != 0) with output matching <pattern>.
err() {
    local desc="$1" pattern="$2"; shift 2
    run "$@"
    if [ "$RC" -ne 0 ] && matches "$pattern"; then pass "$desc"; else fail "$desc (expected failure matching: $pattern, exit $RC)" "$OUT"; fi
}

# has <description> <pattern> <args...>: output matches <pattern>, whatever the exit status.
has() {
    local desc="$1" pattern="$2"; shift 2
    run "$@"
    if matches "$pattern"; then pass "$desc"; else fail "$desc (expected: $pattern)" "$OUT"; fi
}

# then_has / then_lacks <description> <pattern>: check the output of the previous run.
then_has() { if matches "$2"; then pass "$1"; else fail "$1 (expected: $2)" "$OUT"; fi; }
then_lacks() { if matches "$2"; then fail "$1 (unexpected: $2)" "$OUT"; else pass "$1"; fi; }

# info_has <description> <pattern> <command args...>: successful query whose output matches <pattern>.
info_has() {
    local desc="$1" pattern="$2"; shift 2
    run "$@"
    if [ "$RC" -eq 0 ] && matches "$pattern"; then pass "$desc"; else fail "$desc (expected: $pattern)" "$OUT"; fi
}

count_of() { printf '%s\n' "$OUT" | grep -Ec -- "$1"; }

# ca <name> [extra args...]: CA = arguments for a valid private contact (later options win).
ca() {
    local name="$1"; shift
    CA=(--name "$name" --street "Teststrasse 1" --city Wien --postalcode 1010 --country AT
        --email "test-${STAMP}@example.at" --voice "+43.1234567" --type privateperson "$@")
}

# new_contact <var> <description> <contact:create args...>: create a contact, store its handle in <var>.
new_contact() {
    local var="$1" desc="$2" handle
    shift 2
    handle="$(env ${ENV_OVERRIDE[@]+"${ENV_OVERRIDE[@]}"} "${EPP[@]}" contact:create "$@" --output-handle-only -n 2>"$WORK/stderr")"
    RC=$?
    handle="$(printf '%s' "$handle" | tr -d '[:space:]')"
    if [ "$RC" -eq 0 ] && printf '%s' "$handle" | grep -Eq '^[A-Z]+[0-9]+-NICAT$'; then
        pass "$desc → $handle"
    else
        fail "$desc" "stdout: $handle"$'\n'"$(cat "$WORK/stderr")"
        handle=""
    fi
    eval "$var=\$handle"
}

# ---------------------------------------------------------------------------
# Interactive mode (expect)
# ---------------------------------------------------------------------------
DRIVER="$WORK/driver.exp"
cat > "$DRIVER" <<'EXP'
# expect <driver> <steps-file> <command...>
# Each line of the steps file: <regex><TAB><keys>[<TAB><keys>...]. Each key group is sent
# 300ms after the previous one; groups may contain backslash escapes (\r, \x7f).
set timeout 30
set steps [lindex $argv 0]
spawn -noecho {*}[lrange $argv 1 end]
set f [open $steps]
while {[gets $f line] >= 0} {
    if {$line eq ""} { continue }
    set parts [split $line "\t"]
    set pattern [lindex $parts 0]
    expect {
        -re $pattern {}
        timeout { puts "\nEXPECT-TIMEOUT waiting for: $pattern"; exit 97 }
        eof { puts "\nEXPECT-EOF waiting for: $pattern"; exit 98 }
    }
    foreach keys [lrange $parts 1 end] {
        after 300
        send -- [subst -nocommands -novariables $keys]
    }
}
close $f
expect {
    eof {}
    timeout { puts "\nEXPECT-TIMEOUT waiting for the command to finish"; exit 97 }
}
set result [wait]
exit [lindex $result 3]
EXP

ENTER='\r'
CLEAR="$(printf '\\x7f%.0s' $(seq 1 60))"
STEPS_N=0

# interactive <description> <steps...> -- <command args...>
# Each step: "<regex>|<keys>[|<keys>...]". Sets OUT/RC; passes when the command succeeds.
interactive() {
    local desc="$1"; shift
    STEPS_N=$((STEPS_N + 1))
    local file="$WORK/steps.$STEPS_N"
    : > "$file"
    while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do
        printf '%s\n' "$1" | tr '|' '\t' >> "$file"
        shift
    done
    shift
    env ${ENV_OVERRIDE[@]+"${ENV_OVERRIDE[@]}"} expect "$DRIVER" "$file" "${EPP[@]}" "$@" > "$WORK/interactive.$STEPS_N.out" 2>&1
    RC=$?
    OUT="$(perl -pe 's/\e\[[0-9;?]*[A-Za-z]//g; s/\r/\n/g' "$WORK/interactive.$STEPS_N.out")"
    if [ "$RC" -eq 0 ] && matches '^SUCCESS|Nothing to update'; then
        pass "$desc"
    else
        fail "$desc (exit $RC, transcript: $WORK/interactive.$STEPS_N.out)" "$(printf '%s\n' "$OUT" | grep -v '^\s*$' | tail -15)"
    fi
}

# ---------------------------------------------------------------------------
c "1" "EPP-CLI integration test suite"
echo "  Binary:      ${EPP[*]}"
echo "  Prefix:      $P"
echo "  Work dir:    $WORK"
echo "  Registrar B: ${B_USER:-(not set: transfer, poll and withdraw tests skipped)}"
echo "  PW change:   ${PW_USER:-(not set: password change tests skipped)}"

# ===========================================================================
section "1. Offline: commands, help, input validation"
# ===========================================================================
COMMANDS="contact:create contact:delete contact:info contact:update domain:check domain:create domain:delete domain:info domain:transfer-cancel domain:transfer-query domain:transfer-request domain:update domain:withdraw message:poll password:change server:hello self-update"

has "--version prints the version" '^EPP CLI ' --version
run list --raw
for cmd in $COMMANDS; do
    then_has "list contains $cmd" "^$cmd "
done
for cmd in $COMMANDS; do
    has "$cmd --help" '^Usage:' "$cmd" --help
done
has "contact:update --help explains clearing fields" 'empty value to delete' contact:update --help

V=offline
$V err "contact:create: all required options reported" 'Missing required option\(s\): --name, --street, --city, --postalcode, --country, --email, --type' contact:create
$V err "contact:info: --id required" 'Missing required option\(s\): --id' contact:info
$V err "contact:delete: --id required" 'Missing required option\(s\): --id' contact:delete
$V err "contact:update: --id required" 'Missing required option\(s\): --id' contact:update --city Wien
$V err "domain:check: --domain required" 'Missing required option\(s\): --domain' domain:check
$V err "domain:create: all required options reported" 'Missing required option\(s\): --domain, --nameserver, --registrant, --techc, --authinfo' domain:create
$V err "domain:delete: --domain and --scheduledate required" 'Missing required option\(s\): --domain, --scheduledate' domain:delete
$V err "domain:info: --domain required" 'Missing required option\(s\): --domain' domain:info
$V err "domain:transfer-request: --domain required" 'Missing required option\(s\): --domain' domain:transfer-request
$V err "domain:transfer-query: --domain required" 'Missing required option\(s\): --domain' domain:transfer-query
$V err "domain:transfer-cancel: --domain required" 'Missing required option\(s\): --domain' domain:transfer-cancel
$V err "domain:update: --domain required" 'Missing required option\(s\): --domain' domain:update --addns ns1.nic.at
$V err "domain:withdraw: --domain required" 'Missing required option\(s\): --domain' domain:withdraw
$V err "password:change: --newpassword required" 'Missing required option\(s\): --newpassword' password:change

ca "Test Person" --type bogus
$V err "contact:create: invalid --type" '--type must be one of' contact:create "${CA[@]}"
$V err "contact:update: invalid --type" '--type must be one of' contact:update --id X1-NICAT --type bogus
$V err "contact:create: more than 3 streets" '--street: at most 3 values' contact:create --name "Anna Berg" --street 1 --street 2 --street 3 --street 4 --city Graz --postalcode 8010 --country AT --email a@example.at --type privateperson
$V err "contact:update: more than 3 streets" '--street: at most 3 values' contact:update --id X1-NICAT --street 1 --street 2 --street 3 --street 4
$V err "verification report: invalid result" 'must be one of: success, failure' contact:update --id X1-NICAT --verification-report-result maybe --verification-report-date "$REPORT_DATE"
$V err "verification report: date required" 'verification-report-date is required' contact:update --id X1-NICAT --verification-report-result success
$V err "verification report: invalid date" 'is not an ISO 8601 date-time' contact:update --id X1-NICAT --verification-report-result success --verification-report-date yesterday
$V err "verification report: impossible date" 'is not an ISO 8601 date-time' contact:update --id X1-NICAT --verification-report-result success --verification-report-date 2026-02-30T10:00:00Z
$V err "verification report: method, reference and agent required" '--verification-report-method, --verification-report-reference, --verification-report-agent required' contact:update --id X1-NICAT --verification-report-result success --verification-report-date "$REPORT_DATE"
$V err "verification report: missing agent reported" '--verification-report-agent required' contact:update --id X1-NICAT --verification-report-result success --verification-report-date "$REPORT_DATE" --verification-report-method video-ident --verification-report-reference REF-1
$V err "verification report: date without time zone" 'is not an ISO 8601 date-time' contact:update --id X1-NICAT --verification-report-result success --verification-report-date 2026-01-15T10:30:00
ca "Test Person" --verification-report-result success --verification-report-date 15.01.2026
$V err "contact:create: invalid report date" 'is not an ISO 8601' contact:create "${CA[@]}"
$V err "invalid domain name (space)" "'bad domain.at' is not a valid domain name" domain:info --domain "bad domain.at"
$V err "invalid domain name (empty label)" "'a..at' is not a valid domain name" domain:create --domain a..at --registrant R --techc T --authinfo "$AUTH" --parkplatz
$V err "invalid domain name (leading hyphen)" "is not a valid domain name" domain:check --domain=-x.at --domain ok.at
$V err "invalid domain name in an update" "is not a valid domain name" domain:update --domain "x_y.at" --addns ns1.nic.at
$V err "domain:delete: invalid --scheduledate" '--scheduledate must be one of: now, expiration' domain:delete --domain x.at --scheduledate tomorrow
$V err "domain:create: invalid nameserver IP" "'999.1.1.1' is not a valid IPv4/IPv6 address" domain:create --domain x.at --registrant R --techc T --authinfo "$AUTH" --nameserver ns1.x.at/999.1.1.1 --nameserver ns2.x.at
$V err "domain:create: invalid nameserver host" 'is not a host name' domain:create --domain x.at --registrant R --techc T --authinfo "$AUTH" --nameserver "not a host" --nameserver ns2.x.at
$V err "domain:create: invalid DNSSEC record" "invalid DNSSEC record 'garbage'" domain:create --domain x.at --registrant R --techc T --authinfo "$AUTH" --nameserver ns1.nic.at --nameserver ns2.nic.at --secdns garbage
$V err "domain:create: DNSSEC keyTag out of range" 'keyTag must be a number' domain:create --domain x.at --registrant R --techc T --authinfo "$AUTH" --nameserver ns1.nic.at --nameserver ns2.nic.at --secdns "keyTag=>70000, alg=>13, digestType=>2, digest=>'AB'"
$V err "domain:create: DNSSEC digest not hex" 'digest must be hexadecimal' domain:create --domain x.at --registrant R --techc T --authinfo "$AUTH" --nameserver ns1.nic.at --nameserver ns2.nic.at --secdns "keyTag=>1, alg=>13, digestType=>2, digest=>'XYZ'"
$V err "domain:create: several errors reported at once" 'not a host name' domain:create --domain x.at --registrant R --techc T --authinfo "$AUTH" --nameserver "bad host" --nameserver ns2.x.at --secdns garbage
then_has "  → DNSSEC error reported too" 'invalid DNSSEC record'
$V err "domain:create: --parkplatz with --nameserver" 'Either --parkplatz or --nameserver' domain:create --domain x.at --registrant R --techc T --authinfo "$AUTH" --parkplatz --nameserver ns1.nic.at
$V err "domain:update: nothing to update" 'Nothing to update' domain:update --domain x.at
$V err "domain:update: invalid --addns" "'1.2.3' is not a valid" domain:update --domain x.at --addns ns3.x.at/1.2.3
$V err "domain:update: invalid --addsecdns" 'invalid DNSSEC record' domain:update --domain x.at --addsecdns "keyTag=>1"
$V err "domain:update: invalid --delsecdns" 'invalid DNSSEC record' domain:update --domain x.at --delsecdns "alg=>13"
$V err "domain:update: --parkplatz with --addns" 'Either --parkplatz or --addns/--delns' domain:update --domain x.at --parkplatz --addns ns1.nic.at
$V err "domain:update: --delsecdns-all with --delsecdns" 'Either --delsecdns-all or --delsecdns' domain:update --domain x.at --delsecdns-all --delsecdns "$DS1"
$V err "password:change: too short" 'must be 8-16 characters' password:change --newpassword short
$V err "password:change: too long" 'must be 8-16 characters' password:change --newpassword 12345678901234567
$V err "password:change: double whitespace" 'whitespace' password:change --newpassword 'two  spaces'
$V err "--cltrid too short" '--cltrid must be between 4 and 64' domain:info --domain x.at --cltrid abc
$V err "--cltrid too long" '--cltrid must be between 4 and 64' domain:info --domain x.at --cltrid "$(printf 'x%.0s' $(seq 1 65))"
$V err "server:hello has no --cltrid (a hello has no transaction)" 'does not exist' server:hello --cltrid abcd
$V err "unknown option rejected" 'does not exist' domain:info --domain x.at --bogus

if [ -e "$HISTORY" ]; then
    fail "commands rejected before connecting are not recorded in the history" "$(cat "$HISTORY")"
else
    pass "commands rejected before connecting are not recorded in the history"
fi

$V err "connection errors are reported" 'ERROR' domain:info --domain y.at
if grep -q -- 'domain:info -n --domain=y.at' "$HISTORY" 2>/dev/null && grep -q '(exit 1)' "$HISTORY"; then
    pass "  → recorded in the history with exit 1"
else
    fail "  → recorded in the history with exit 1" "$(cat "$HISTORY" 2>/dev/null)"
fi

if [ "${EPP[0]}" = "php" ]; then
    err "self-update refuses to run from a source checkout" 'Cannot self-update a development version' self-update
else
    skip "self-update from source" "binary under test is a release build"
fi

# ===========================================================================
section "2. Session: hello, language/version, cltrid, logdir, -v"
# ===========================================================================
ok "server:hello" server:hello
if [ "$RC" -ne 0 ]; then
    c 31 "Cannot reach the EPP server with the configured credentials. Aborting."
    exit 1
fi
then_lacks "non-interactive runs print no CLI equivalent" '^CLI:'
then_lacks "no connection notice without -v" 'NOTE|WARNING'
has "hello --lang en --ver 1.0 verified" 'Verification: \[OK\]' server:hello --lang en --ver 1.0
has "hello with an unsupported version reports it" 'Verification: \[Failed\]' server:hello --lang en --ver 9.9
ok "-v still succeeds" server:hello -v

ok "domain:check with a custom --cltrid" domain:check --domain "$P-free.at" --cltrid "TEST-${STAMP}"
then_has "  → custom clTRID echoed" "clTRID: TEST-${STAMP}"
mkdir -p "$WORK/logs"
ok "domain:check with --logdir" domain:check --domain "$P-free.at" --logdir "$WORK/logs"
if grep -qs '<domain:check' "$WORK"/logs/*; then
    pass "  → --logdir receives the EPP XML exchange"
else
    fail "  → --logdir receives the EPP XML exchange" "$(ls -la "$WORK/logs")"
fi

# ===========================================================================
section "3. Contacts"
# ===========================================================================
ca "Rita Registrant"
new_contact C_REG "create private person (registrant)" "${CA[@]}"
ca "Tom Tech"
new_contact C_TECH "create second private person (tech)" "${CA[@]}"
new_contact C_ORG "create organisation with org, 3 streets and state" --name "Otto Org" --org "Example Org GmbH" \
    --street "Hauptstrasse 1" --street "Stiege 2" --street "Top 3" --city Innsbruck --postalcode 6020 --sp Tirol \
    --country AT --email "org-${STAMP}@example.at" --voice "+43.512123456" --type organisation
new_contact C_ROLE "create role contact" --name "Hostmaster Team" --street "Netzweg 5" --city Graz --postalcode 8010 \
    --country AT --email "hm-${STAMP}@example.at" --voice "+43.316123" --type role
ca "Vera Verified" --verification-report-result success --verification-report-date "$REPORT_DATE" \
    --verification-report-method "id-document" --verification-report-reference "REF-${STAMP}" --verification-report-agent "Agent-007"
new_contact C_VR "create contact with a NIS2 verification report (all fields)" "${CA[@]}"
ca "Alias Report" --verification-report-status success "${REPORT[@]}"
new_contact C_ALIAS "create contact with deprecated --verification-report-status" "${CA[@]}"
ca "Thea Throwaway"
new_contact C_TMP "create throwaway contact" "${CA[@]}"
ca "Nina Novoice" --voice ""
new_contact C_NOVOICE "create contact without phone number" "${CA[@]}"
ca "Plain Output"
ok "contact:create without --output-handle-only prints details" contact:create "${CA[@]}"
then_has "  → including the handle" 'ATTR: ID: '

info_has "info: org" '^ATTR: org: Example Org GmbH$' contact:info --id "$C_ORG"
then_has "info: name" '^ATTR: name: Otto Org$'
then_has "info: street 1" '^ATTR: street: Hauptstrasse 1$'
then_has "info: street 2" '^ATTR: street: Stiege 2$'
then_has "info: street 3" '^ATTR: street: Top 3$'
then_has "info: city" '^ATTR: city: Innsbruck$'
then_has "info: postal code" '^ATTR: pc: 6020$'
then_has "info: state" '^ATTR: sp: Tirol$'
then_has "info: country" '^ATTR: cc: AT$'
then_has "info: email" "^ATTR: email: org-${STAMP}@example.at$"
then_has "info: voice" '^ATTR: voice: \+43\.512123456$'
then_has "info: type" '^ATTR: type: organisation$'
info_has "info: role type" '^ATTR: type: role$' contact:info --id "$C_ROLE"
info_has "info: verification result" '^ATTR: verification-report-result: success$' contact:info --id "$C_VR"
then_has "info: verification method" '^ATTR: verification-report-method: id-document$'
then_has "info: verification reference" "^ATTR: verification-report-reference: REF-${STAMP}$"
then_has "info: verification agent" '^ATTR: verification-report-agent: Agent-007$'
then_has "info: verification date" '^ATTR: verification-report-date: 2026-01-15'
info_has "info: deprecated alias stored the report" 'verification-report-result: success' contact:info --id "$C_ALIAS"
info_has "info: contact without phone" '^ATTR: name: Nina Novoice$' contact:info --id "$C_NOVOICE"
then_lacks "  → no voice" '^ATTR: voice:'

ca "Fay Failure" --verification-report-result failure "${REPORT[@]}"
has "verification result 'failure' (accepted, or refused by registry policy)" '^SUCCESS|EPP-Protocol-InvalidValue|Error 2306' contact:create "${CA[@]}"

ca "Eve Email" --email not-an-email
err "registry rejects an invalid email" 'Contact-InvalidEmail' contact:create "${CA[@]}"
ca "Carl Country" --country XX
err "registry rejects an invalid country" 'Contact-InvalidCountry' contact:create "${CA[@]}"
ca "Sam Single" --street "Weg 1" --name "Sam"
err "registry rejects a single-word person name" 'Contact-InvalidName' contact:create "${CA[@]}"
ca "Jürgen Müller"
run contact:create "${CA[@]}"
if [ "$RC" -eq 0 ]; then pass "non-ASCII name accepted"; else known "the registry rejects non-ASCII names (Contact-InvalidName)"; fi
err "info on a non-existing contact" 'Error 2303' contact:info --id "ZZ999999999-NICAT"

ok "update name" contact:update --id "$C_TMP" --name "Thea Renamed"
info_has "  → name changed" '^ATTR: name: Thea Renamed$' contact:info --id "$C_TMP"
ok "update streets (1 → 3)" contact:update --id "$C_TMP" --street "Neugasse 1" --street "Hof 2" --street "Tuer 3"
info_has "  → 3 streets" '^ATTR: street: Tuer 3$' contact:info --id "$C_TMP"
ok "update streets (3 → 1)" contact:update --id "$C_TMP" --street "Einweg 9"
run contact:info --id "$C_TMP"
if [ "$(count_of '^ATTR: street:')" -eq 1 ] && matches '^ATTR: street: Einweg 9$'; then pass "  → 1 street"; else fail "  → 1 street" "$OUT"; fi
ok "update city" contact:update --id "$C_TMP" --city Salzburg
info_has "  → city changed" '^ATTR: city: Salzburg$' contact:info --id "$C_TMP"
ok "update postal code" contact:update --id "$C_TMP" --postalcode 5020
info_has "  → postal code changed" '^ATTR: pc: 5020$' contact:info --id "$C_TMP"
ok "update country, city and postal code" contact:update --id "$C_TMP" --country DE --postalcode 80331 --city Muenchen
info_has "  → country changed" '^ATTR: cc: DE$' contact:info --id "$C_TMP"
ok "update email" contact:update --id "$C_TMP" --email "new-${STAMP}@example.at"
info_has "  → email changed" "^ATTR: email: new-${STAMP}@example.at$" contact:info --id "$C_TMP"
ok "update voice" contact:update --id "$C_TMP" --voice "+43.662999"
info_has "  → voice changed" '^ATTR: voice: \+43\.662999$' contact:info --id "$C_TMP"
ok "set org and state" contact:update --id "$C_TMP" --org "Side Business KG" --sp Bayern
info_has "  → org set" '^ATTR: org: Side Business KG$' contact:info --id "$C_TMP"
then_has "  → state set" '^ATTR: sp: Bayern$'
ok "update type (privateperson → organisation)" contact:update --id "$C_TMP" --type organisation
info_has "  → type changed" '^ATTR: type: organisation$' contact:info --id "$C_TMP"
err "clearing the org of an organisation is refused by the registry" 'Contact-UnnamedOrganization' contact:update --id "$C_TMP" --org ""
ok "update type back to privateperson" contact:update --id "$C_TMP" --type privateperson
ok "clear org, state and voice with empty values" contact:update --id "$C_TMP" --org "" --sp "" --voice ""
info_has "  → contact still readable" '^ATTR: name: Thea Renamed$' contact:info --id "$C_TMP"
then_lacks "  → org cleared" '^ATTR: org:'
then_lacks "  → state cleared" '^ATTR: sp:'
then_lacks "  → voice cleared" '^ATTR: voice:'
has "clearing already empty fields sends nothing" 'Nothing to update' contact:update --id "$C_TMP" --org "" --sp ""
ok "update several fields at once" contact:update --id "$C_TMP" --name "Thea Multi" --city Linz --postalcode 4020 --country AT --voice "+43.732111"
info_has "  → city applied" '^ATTR: city: Linz$' contact:info --id "$C_TMP"
then_has "  → name applied" '^ATTR: name: Thea Multi$'
then_has "  → voice applied" '^ATTR: voice: \+43\.732111$'
has "unchanged value sends nothing" 'Nothing to update' contact:update --id "$C_TMP" --city Linz
has "no options sends nothing" 'Nothing to update' contact:update --id "$C_TMP"
ok "verification report only (no field changes)" contact:update --id "$C_TMP" --verification-report-result success \
    --verification-report-date "$REPORT_DATE" --verification-report-method "video-ident" --verification-report-reference "R2-${STAMP}" --verification-report-agent "Agent-X"
info_has "  → report stored" '^ATTR: verification-report-method: video-ident$' contact:info --id "$C_TMP"
ok "field change and verification report together" contact:update --id "$C_TMP" --city Wels \
    --verification-report-result success "${REPORT[@]}"
info_has "  → city changed" '^ATTR: city: Wels$' contact:info --id "$C_TMP"
err "update a non-existing contact" 'Error 2303' contact:update --id "ZZ999999999-NICAT" --city Wien
ok "delete an unlinked contact" contact:delete --id "$C_TMP"
err "  → deleting it again fails" 'Error 2303' contact:delete --id "$C_TMP"

# ===========================================================================
section "4. Domains: check, create, info"
# ===========================================================================
D_MAIN="$P-main.at"
D_GLUE="$P-glue.at"
D_SEC="$P-sec.at"
D_PARK="$P-park.at"
D_DEL="$P-del.at"
D_EXP="$P-exp.at"
D_XFER="$P-xfer.at"
D_CO="$P.co.at"
D_OR="$P.or.at"
D_UP="$(printf '%s' "$P-upper.at" | tr '[:lower:]' '[:upper:]')"
D_IDN_U="müller-$P.at"
D_IDN_A=""

has "check several domains in one request" "^ATTR: $D_MAIN NO" domain:check --domain "$D_MAIN" --domain "$D_GLUE" --domain "$D_CO"
then_has "  → second domain" "^ATTR: $D_GLUE NO"
then_has "  → third domain" "^ATTR: $D_CO NO"

ok "create with two nameservers and two tech contacts" domain:create --domain "$D_MAIN" --registrant "$C_REG" \
    --techc "$C_TECH" --techc "$C_ROLE" --authinfo "$AUTH" --nameserver ns1.nic.at --nameserver ns2.nic.at
has "check reports the new domain as taken" "^ATTR: $D_MAIN YES" domain:check --domain "$D_MAIN"
ok "create with in-zone glue (IPv4 + IPv6 on one host)" domain:create --domain "$D_GLUE" --registrant "$C_REG" \
    --techc "$C_TECH" --authinfo "$AUTH" --nameserver "ns1.$D_GLUE/$GLUE_V4/$GLUE_V6" --nameserver ns2.nic.at
ok "create with a DNSSEC record" domain:create --domain "$D_SEC" --registrant "$C_REG" --techc "$C_TECH" \
    --authinfo "$AUTH" --nameserver ns1.nic.at --nameserver ns2.nic.at --secdns "$DS1"
ok "create with --parkplatz" domain:create --domain "$D_PARK" --registrant "$C_ORG" --techc "$C_TECH" --authinfo "$AUTH" --parkplatz
for d in "$D_DEL" "$D_EXP" "$D_XFER"; do
    ok "create $d" domain:create --domain "$d" --registrant "$C_REG" --techc "$C_TECH" --authinfo "$AUTH" --parkplatz
done
ok "create a .co.at domain" domain:create --domain "$D_CO" --registrant "$C_REG" --techc "$C_TECH" --authinfo "$AUTH" --parkplatz
ok "create a .or.at domain" domain:create --domain "$D_OR" --registrant "$C_REG" --techc "$C_TECH" --authinfo "$AUTH" --parkplatz
ok "create with an upper-case name" domain:create --domain "$D_UP" --registrant "$C_REG" --techc "$C_TECH" --authinfo "$AUTH" --parkplatz
info_has "  → stored in lower case" "^ATTR: name: $(printf '%s' "$D_UP" | tr '[:upper:]' '[:lower:]')$" domain:info --domain "$D_UP"
has "check a Unicode domain name (converted to punycode)" "^ATTR: xn--mller-$P-[a-z0-9]+\.at NO" domain:check --domain "$D_IDN_U"
D_IDN_A="$(printf '%s\n' "$OUT" | sed -n 's/^ATTR: \(xn--[^ ]*\) .*/\1/p')"
ok "create an IDN domain given in Unicode, with an IDN glue nameserver" domain:create --domain "$D_IDN_U" --registrant "$C_REG" --techc "$C_TECH" \
    --authinfo "$AUTH" --nameserver "ns1.$D_IDN_U/$GLUE_V4" --nameserver ns2.nic.at
info_has "  → stored as punycode" "^ATTR: name: $D_IDN_A$" domain:info --domain "$D_IDN_U"
then_has "  → glue host as punycode" "^ATTR: hostName: ns1.$D_IDN_A$"
info_has "info by punycode name" "^ATTR: name: $D_IDN_A$" domain:info --domain "$D_IDN_A"
ok "update an IDN domain by its Unicode name" domain:update --domain "$D_IDN_U" --addns ns3.nic.at
ok "remove an IDN glue nameserver by its Unicode name" domain:update --domain "$D_IDN_U" --delns "ns1.$D_IDN_U"
run domain:info --domain "$D_IDN_A"; then_lacks "  → removed" "hostName: ns1.$D_IDN_A"
if grep -q -- "domain:create -n --domain='$D_IDN_U' " "$HISTORY"; then pass "  → history keeps the name as typed"; else fail "  → history keeps the name as typed" "$(tail -4 "$HISTORY")"; fi
has "check a domain with ß (non-transitional: not mapped to ss)" "^ATTR: xn--strae-$P-[a-z0-9]+\.at " domain:check --domain "straße-$P.at"

err "duplicate create fails" 'Domain-AlreadyExists' domain:create --domain "$D_MAIN" --registrant "$C_REG" --techc "$C_TECH" --authinfo "$AUTH" --parkplatz
err "a single nameserver is refused by the registry" 'Domain-MissingNameservers' domain:create --domain "$P-onens.at" --registrant "$C_REG" --techc "$C_TECH" --authinfo "$AUTH" --nameserver ns1.nic.at
err "registrant without phone number is refused" 'invalid data in field \[voice\]' domain:create --domain "$P-novoice.at" --registrant "$C_NOVOICE" --techc "$C_TECH" --authinfo "$AUTH" --parkplatz
err "unknown registrant is refused" 'ERROR' domain:create --domain "$P-noreg.at" --registrant "ZZ999999999-NICAT" --techc "$C_TECH" --authinfo "$AUTH" --parkplatz
err "info on a non-existing domain" 'Error 2303' domain:info --domain "$P-missing.at"

info_has "info: registrant" "^ATTR: registrant: ${C_REG%-NICAT}" domain:info --domain "$D_MAIN"
then_has "info: first tech contact" "^ATTR: tech: ${C_TECH%-NICAT}"
then_has "info: second tech contact" "^ATTR: tech: ${C_ROLE%-NICAT}"
then_has "info: nameserver 1" '^ATTR: hostName: ns1.nic.at$'
then_has "info: nameserver 2" '^ATTR: hostName: ns2.nic.at$'
then_has "info: authinfo" "^ATTR: authInfo: $AUTH$"
then_has "info: crDate" '^ATTR: crDate: [0-9]{4}-'
CLID_A="$(printf '%s\n' "$OUT" | sed -n 's/^ATTR: clID: //p' | head -1)"
info_has "info: glue host" "^ATTR: hostName: ns1.$D_GLUE$" domain:info --domain "$D_GLUE"
then_has "info: IPv4 glue" "^ATTR: hostAddr: $GLUE_V4$"
then_has "info: IPv6 glue" "^ATTR: hostAddr: $GLUE_V6$"
if [ "$(count_of "^ATTR: hostName: ns1.$D_GLUE$")" -eq 1 ]; then pass "info: glue host listed once"; else fail "info: glue host listed once" "$OUT"; fi
info_has "info: DNSSEC keyTag" '^ATTR: keyTag: 12345$' domain:info --domain "$D_SEC"
then_has "info: DNSSEC algorithm" '^ATTR: alg: 13$'
then_has "info: DNSSEC digest type" '^ATTR: digestType: 2$'
then_has "info: DNSSEC digest" '^ATTR: digest: 4a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f9$'
info_has "info: parkplatz1" '^ATTR: hostName: parkplatz1.nic.at$' domain:info --domain "$D_PARK"
then_has "info: parkplatz2" '^ATTR: hostName: parkplatz2.nic.at$'
then_has "info: parkplatz3" '^ATTR: hostName: parkplatz3.nic.at$'

# ===========================================================================
section "5. Domains: update"
# ===========================================================================
ok "add a nameserver" domain:update --domain "$D_MAIN" --addns ns3.nic.at
info_has "  → added" '^ATTR: hostName: ns3.nic.at$' domain:info --domain "$D_MAIN"
ok "remove a nameserver" domain:update --domain "$D_MAIN" --delns ns3.nic.at
run domain:info --domain "$D_MAIN"; then_lacks "  → removed" 'hostName: ns3.nic.at'
ok "add an in-zone nameserver with IPv6 glue" domain:update --domain "$D_GLUE" --addns "ns3.$D_GLUE/2a02:850:8::7"
info_has "  → glue stored" '^ATTR: hostAddr: 2a02:850:8::7$' domain:info --domain "$D_GLUE"
ok "remove a glue nameserver given with its addresses" domain:update --domain "$D_GLUE" --delns "ns3.$D_GLUE/2a02:850:8::7"
run domain:info --domain "$D_GLUE"; then_lacks "  → removed" "hostName: ns3.$D_GLUE"
ok "replace a nameserver (add + remove in one update)" domain:update --domain "$D_MAIN" --addns ns3.nic.at --delns ns2.nic.at
info_has "  → ns3 present" '^ATTR: hostName: ns3.nic.at$' domain:info --domain "$D_MAIN"
then_lacks "  → ns2 gone" 'hostName: ns2.nic.at'
err "removing a nameserver that is not set fails" 'Domain-NameserverNotFound' domain:update --domain "$D_MAIN" --delns ns9.nic.at
ok "add status clientHold with a message" domain:update --domain "$D_MAIN" --addstatus "clientHold/held by test"
info_has "  → status with message" '^ATTR: status: clientHold // held by test$' domain:info --domain "$D_MAIN"
ok "remove status clientHold" domain:update --domain "$D_MAIN" --delstatus clientHold
run domain:info --domain "$D_MAIN"; then_lacks "  → removed" 'status: clientHold'
err "clientTransferProhibited is not allowed at nic.at" 'ERROR' domain:update --domain "$D_MAIN" --addstatus clientTransferProhibited
ok "change registrant" domain:update --domain "$D_MAIN" --registrant "$C_ORG"
info_has "  → registrant changed" "^ATTR: registrant: ${C_ORG%-NICAT}" domain:info --domain "$D_MAIN"
ok "add a tech contact" domain:update --domain "$D_MAIN" --addtechc "$C_VR"
info_has "  → added" "^ATTR: tech: ${C_VR%-NICAT}" domain:info --domain "$D_MAIN"
ok "remove a tech contact" domain:update --domain "$D_MAIN" --deltechc "$C_ROLE"
run domain:info --domain "$D_MAIN"; then_lacks "  → removed" "tech: ${C_ROLE%-NICAT}"
ok "change authinfo" domain:update --domain "$D_MAIN" --authinfo "$AUTH2"
info_has "  → authinfo changed" "^ATTR: authInfo: $AUTH2$" domain:info --domain "$D_MAIN"
ok "add a second DNSSEC record" domain:update --domain "$D_SEC" --addsecdns "$DS2"
run domain:info --domain "$D_SEC"
if [ "$(count_of '^ATTR: keyTag:')" -eq 2 ]; then pass "  → 2 DS records"; else fail "  → 2 DS records" "$OUT"; fi
ok "remove one DNSSEC record" domain:update --domain "$D_SEC" --delsecdns "$DS2"
run domain:info --domain "$D_SEC"; then_lacks "  → removed" 'keyTag: 222$'
then_has "  → other one kept" '^ATTR: keyTag: 12345$'
ok "remove all DNSSEC records" domain:update --domain "$D_SEC" --delsecdns-all
run domain:info --domain "$D_SEC"; then_lacks "  → none left" 'keyTag:'
ok "add DNSSEC to a domain without" domain:update --domain "$D_SEC" --addsecdns "$DS1"
info_has "  → added" '^ATTR: keyTag: 12345$' domain:info --domain "$D_SEC"
ok "several changes in one update" domain:update --domain "$D_MAIN" --addns ns2.nic.at --addtechc "$C_ROLE" \
    --addstatus clientHold --authinfo "$AUTH"
info_has "  → nameserver" '^ATTR: hostName: ns2.nic.at$' domain:info --domain "$D_MAIN"
then_has "  → tech contact" "^ATTR: tech: ${C_ROLE%-NICAT}"
then_has "  → status" '^ATTR: status: clientHold'
then_has "  → authinfo" "^ATTR: authInfo: $AUTH$"
ok "undo status" domain:update --domain "$D_MAIN" --delstatus clientHold
ok "move to the parking nameservers" domain:update --domain "$D_MAIN" --parkplatz
run domain:info --domain "$D_MAIN"
then_has "  → parkplatz1-3" '^ATTR: hostName: parkplatz3.nic.at$'
then_lacks "  → previous nameservers removed" 'hostName: ns[0-9].nic.at'
has "--parkplatz again is a no-op" 'already set to Parkplatz' domain:update --domain "$D_MAIN" --parkplatz
ok "move away from the parking nameservers" domain:update --domain "$D_MAIN" --addns ns1.nic.at --addns ns2.nic.at \
    --delns parkplatz1.nic.at --delns parkplatz2.nic.at --delns parkplatz3.nic.at
info_has "  → back on ns1/ns2" '^ATTR: hostName: ns1.nic.at$' domain:info --domain "$D_MAIN"
then_lacks "  → no parking nameservers" 'parkplatz'
err "update of a non-existing domain" 'ERROR' domain:update --domain "$P-missing.at" --addns ns3.nic.at

# ===========================================================================
section "6. Domains: delete, hold, restore"
# ===========================================================================
ok "delete at expiration" domain:delete --domain "$D_EXP" --scheduledate expiration
ok "restore (cancel the scheduled deletion)" domain:update --domain "$D_EXP" --restore
info_has "  → domain readable" "^ATTR: name: $D_EXP$" domain:info --domain "$D_EXP"
then_lacks "  → not on hold" 'serverHold'
ok "delete now" domain:delete --domain "$D_DEL" --scheduledate now
info_has "  → on hold" '^ATTR: status: serverHold' domain:info --domain "$D_DEL"
has "  → check still reports it as taken" "^ATTR: $D_DEL YES" domain:check --domain "$D_DEL"
ok "restore" domain:update --domain "$D_DEL" --restore
info_has "  → active again" "^ATTR: name: $D_DEL$" domain:info --domain "$D_DEL"
then_lacks "  → hold removed" 'serverHold'
ok "update after restore" domain:update --domain "$D_DEL" --authinfo "$AUTH2"
ok "delete again" domain:delete --domain "$D_DEL" --scheduledate now
err "delete a non-existing domain" 'ERROR' domain:delete --domain "$P-missing.at" --scheduledate now
err "a contact linked to a domain cannot be deleted" 'Contact-DeleteLinked' contact:delete --id "$C_REG"

# ===========================================================================
section "7. Transfers and poll messages"
# ===========================================================================
if [ -z "$B_USER" ]; then
    skip "transfers and poll" "EPP_TEST_B_USERNAME not set"
else
    as_b ok "registrar B can log in" server:hello
    as_b err "transfer-request with a wrong authinfo" 'ERROR' domain:transfer-request --domain "$D_XFER" --authinfo "Wrong!12345"
    as_b err "transfer-query without a pending transfer" 'ERROR' domain:transfer-query --domain "$D_XFER"
    as_b err "transfer-cancel without a pending transfer" 'ERROR' domain:transfer-cancel --domain "$D_XFER"
    as_b ok "transfer-request with the right authinfo" domain:transfer-request --domain "$D_XFER" --authinfo "$AUTH"
    then_has "  → domain name" "^ATTR: name: $D_XFER$"
    then_has "  → transfer status" '^ATTR: trStatus: '
    then_has "  → requesting registrar" '^ATTR: reID: '
    as_b info_has "B is now the sponsoring registrar" '^ATTR: clID: ' domain:info --domain "$D_XFER"
    CLID_B="$(printf '%s\n' "$OUT" | sed -n 's/^ATTR: clID: //p' | head -1)"
    if [ -n "$CLID_B" ] && [ "$CLID_B" != "$CLID_A" ]; then pass "  → clID changed ($CLID_A → $CLID_B)"; else fail "  → clID changed" "$OUT"; fi
    err "A can no longer update the domain" 'ERROR' domain:update --domain "$D_XFER" --addns ns3.nic.at
    as_b err "transfer to the current sponsor is refused" 'ERROR' domain:transfer-request --domain "$D_XFER" --authinfo "$AUTH"
    as_b ok "B can update the transferred domain" domain:update --domain "$D_XFER" --authinfo "$AUTH2"

    has "poll shows queued messages" '^SUCCESS: 1301' message:poll
    then_has "  → message count" '^Messages waiting: [1-9]'
    then_has "  → message type" '^message type: '
    found=""
    for _ in $(seq 1 100); do
        run message:poll --delete-after-poll
        matches "$D_XFER" && { found=1; break; }
        matches '^SUCCESS: 1300' && break
        matches '^Message [0-9]+ deleted' || break
    done
    if [ -n "$found" ]; then pass "A got a poll message about the transferred domain"; else fail "A got a poll message about the transferred domain" "$OUT"; fi
    then_has "  → acknowledged with --delete-after-poll" '^Message [0-9]+ deleted'
    if [ -n "$found" ]; then
        run message:poll --delete-after-poll
        then_lacks "  → not delivered again" "$D_XFER"
        for _ in $(seq 1 100); do
            matches '^Message [0-9]+ deleted' || break
            run message:poll --delete-after-poll
        done
    fi
    has "empty queue reported" '^SUCCESS: 1300' message:poll
fi

# ===========================================================================
section "8. Withdraw"
# ===========================================================================
if [ -z "$B_USER" ]; then
    skip "withdraw" "EPP_TEST_B_USERNAME not set"
else
    ca "Bruno Bee"
    as_b new_contact C_B "registrar B creates a contact" "${CA[@]}"
    as_b ok "B creates a domain" domain:create --domain "$P-wd.at" --registrant "$C_B" --techc "$C_B" --authinfo "$AUTH" --parkplatz
    as_b ok "B creates another domain" domain:create --domain "$P-wdz.at" --registrant "$C_B" --techc "$C_B" --authinfo "$AUTH" --parkplatz
    as_b ok "withdraw" domain:withdraw --domain "$P-wd.at"
    as_b run domain:info --domain "$P-wd.at"
    then_lacks "  → B is no longer the sponsor" "^ATTR: clID: ${CLID_B:-__none__}$"
    as_b ok "withdraw --deletezone" domain:withdraw --domain "$P-wdz.at" --deletezone
    as_b err "withdraw a domain of another registrar" 'ERROR' domain:withdraw --domain "$D_PARK"
fi

# ===========================================================================
section "9. Password change"
# ===========================================================================
if [ -z "$PW_USER" ]; then
    skip "password change" "EPP_TEST_PW_USERNAME not set"
else
    NEWPW="Np${STAMP: -8}x"
    with_env "EPP_USERNAME=$PW_USER" "EPP_PASSWORD=$PW_PASS" -- ok "change password" password:change --newpassword "$NEWPW"
    with_env "EPP_USERNAME=$PW_USER" "EPP_PASSWORD=$PW_PASS" -- err "the old password no longer works" 'ERROR' server:hello
    with_env "EPP_USERNAME=$PW_USER" "EPP_PASSWORD=$NEWPW" -- ok "log in with the new password" server:hello
    with_env "EPP_USERNAME=$PW_USER" "EPP_PASSWORD=$NEWPW" -- ok "change it back" password:change --newpassword "$PW_PASS"
    with_env "EPP_USERNAME=$PW_USER" "EPP_PASSWORD=$PW_PASS" -- ok "log in with the original password" server:hello
fi

# ===========================================================================
section "10. Command history"
# ===========================================================================
if [ -f "$HISTORY" ]; then pass "history file written to the current directory"; else fail "history file written to the current directory"; fi
if grep -q -- "domain:create -n --domain=$D_MAIN " "$HISTORY"; then pass "executed commands recorded as -n command lines"; else fail "executed commands recorded as -n command lines" "$(tail -5 "$HISTORY")"; fi
if grep -Eq '^# [0-9]{4}-[0-9]{2}-[0-9]{2} [0-9:]{8} [+-][0-9]{2}:[0-9]{2} \(exit 0\)$' "$HISTORY"; then pass "entries carry timestamp and exit code"; else fail "entries carry timestamp and exit code" "$(head -4 "$HISTORY")"; fi
if grep -q -- "--authinfo='\*\*\*'" "$HISTORY"; then pass "authinfo masked"; else fail "authinfo masked"; fi
if grep -qF -- "$AUTH" "$HISTORY" || grep -qF -- "$AUTH2" "$HISTORY"; then fail "no authinfo in clear text" "$(grep -nF -- "$AUTH" "$HISTORY")"; else pass "no authinfo in clear text"; fi
if [ -n "$PW_USER" ]; then
    if grep -q -- "--newpassword='\*\*\*'" "$HISTORY" && ! grep -qF -- "$NEWPW" "$HISTORY"; then pass "new password masked"; else fail "new password masked"; fi
fi
if grep -q -- "--org='' --sp='' --voice=''" "$HISTORY"; then pass "cleared fields recorded as empty values"; else fail "cleared fields recorded as empty values"; fi
if grep -q -- "--parkplatz" "$HISTORY"; then pass "--parkplatz recorded"; else fail "--parkplatz recorded"; fi
LINE="$(grep -- "domain:info -n --domain=$D_GLUE" "$HISTORY" | tail -1)"
if [ -n "$LINE" ] && OUT="$(bash -c "$LINE" 2>&1)" && matches "^ATTR: name: $D_GLUE$"; then pass "replaying a recorded line works"; else fail "replaying a recorded line works" "$LINE"$'\n'"$OUT"; fi
LINE="$(grep -- "contact:create -n --name='Otto Org'" "$HISTORY" | tail -1)"
if [ -n "$LINE" ] && OUT="$(bash -c "$LINE" 2>&1)" && matches '^[A-Z]+[0-9]+-NICAT$'; then pass "replaying a line with quoted values works"; else fail "replaying a line with quoted values works" "$LINE"$'\n'"$OUT"; fi
HANDLE="$(printf '%s\n' "$OUT" | grep -E '^[A-Z]+[0-9]+-NICAT$')"
[ -n "$HANDLE" ] && run contact:delete --id "$HANDLE"

# ===========================================================================
section "11. Interactive mode"
# ===========================================================================
if ! command -v expect >/dev/null 2>&1 || ! command -v perl >/dev/null 2>&1; then
    skip "interactive tests" "expect or perl not installed"
else
    ca "Ian Interactive"
    interactive "contact:create: values from the command line, Enter through every prompt" \
        "Contact name|$ENTER" "Organisation name|$ENTER" "Street address #1|$ENTER" "Add another Street address|$ENTER" \
        "City:|$ENTER" "Postal code|$ENTER" "State/Province|$ENTER" "Country code|$ENTER" "Email address|$ENTER" \
        "Phone number|$ENTER" "Contact type|$ENTER" "Attach a NIS2 verification report|$ENTER" \
        -- contact:create "${CA[@]}"
    then_has "  → CLI equivalent printed" "CLI: .*contact:create -n --name='Ian Interactive'"
    I_HANDLE="$(printf '%s\n' "$OUT" | sed -n 's/^ATTR: ID: //p' | head -1)"
    if grep -q -- "contact:create -n --name='Ian Interactive'" "$HISTORY"; then pass "  → recorded in the history"; else fail "  → recorded in the history"; fi

    interactive "contact:create: values typed in, NIS2 report attached" \
        "Contact name|Ina Typed|$ENTER" "Organisation name|$ENTER" "Street address|Tippgasse 4|$ENTER" "Add another Street address|$ENTER" \
        "City:|Wien|$ENTER" "Postal code|1030|$ENTER" "State/Province|$ENTER" "Country code|AT|$ENTER" \
        "Email address|ina-${STAMP}@example.at|$ENTER" "Phone number|+43.1555666|$ENTER" "Contact type|$ENTER" \
        "Attach a NIS2 verification report|y|$ENTER" "Verification result|$ENTER" "Verification date|$ENTER" \
        "Verification method|phone-call|$ENTER" "Verification reference|T-${STAMP}|$ENTER" "Verification agent|Agent-I|$ENTER" \
        -- contact:create
    then_has "  → report in the CLI equivalent" 'verification-report-result=success.*verification-report-method=phone-call'

    ca "Dora Datecheck" --verification-report-method phone-call --verification-report-reference "D-${STAMP}" --verification-report-agent Agent-D
    interactive "contact:create: invalid date rejected in the prompt, then corrected" \
        "Contact name|$ENTER" "Organisation name|$ENTER" "Street address #1|$ENTER" "Add another Street address|$ENTER" \
        "City:|$ENTER" "Postal code|$ENTER" "State/Province|$ENTER" "Country code|$ENTER" "Email address|$ENTER" \
        "Phone number|$ENTER" "Contact type|$ENTER" "Attach a NIS2 verification report|y|$ENTER" "Verification result|$ENTER" \
        "Verification date|$CLEAR|yesterday|$ENTER" "is not an ISO 8601 date-time|$CLEAR|$REPORT_DATE|$ENTER" \
        "Verification method|$ENTER" "Verification reference|$ENTER" "Verification agent|$ENTER" \
        -- contact:create "${CA[@]}"

    if [ -n "$I_HANDLE" ]; then
        interactive "contact:update: change two fields, keep the rest" \
            "Contact ID to update|$ENTER" "Contact name|$ENTER" "Organisation name|$ENTER" "Street address #1|$ENTER" \
            "Add another Street address|$ENTER" "City:|$CLEAR|Graz|$ENTER" "Postal code|$CLEAR|8010|$ENTER" "State/Province|$ENTER" \
            "Country code|$ENTER" "Email address|$ENTER" "Phone number|$ENTER" "Contact type|$ENTER" \
            "Attach a NIS2 verification report|$ENTER" \
            -- contact:update --id "$I_HANDLE"
        then_has "  → only changed fields in the CLI equivalent" "CLI: .*contact:update -n --id=$I_HANDLE --city=Graz --postalcode=8010$"
        info_has "  → applied" '^ATTR: city: Graz$' contact:info --id "$I_HANDLE"

        interactive "contact:update: clear the phone number in the prompt" \
            "Contact ID to update|$ENTER" "Contact name|$ENTER" "Organisation name|$ENTER" "Street address #1|$ENTER" \
            "Add another Street address|$ENTER" "City:|$ENTER" "Postal code|$ENTER" "State/Province|$ENTER" \
            "Country code|$ENTER" "Email address|$ENTER" "Phone number|$CLEAR|$ENTER" "Contact type|$ENTER" \
            "Attach a NIS2 verification report|$ENTER" \
            -- contact:update --id "$I_HANDLE"
        then_has "  → recorded as --voice=''" "CLI: .*--voice=''"
        run contact:info --id "$I_HANDLE"; then_lacks "  → phone removed" '^ATTR: voice:'

        interactive "contact:update: no changes" \
            "Contact ID to update|$ENTER" "Contact name|$ENTER" "Organisation name|$ENTER" "Street address #1|$ENTER" \
            "Add another Street address|$ENTER" "City:|$ENTER" "Postal code|$ENTER" "State/Province|$ENTER" \
            "Country code|$ENTER" "Email address|$ENTER" "Phone number|$ENTER" "Contact type|$ENTER" \
            "Attach a NIS2 verification report|$ENTER" \
            -- contact:update --id "$I_HANDLE"
        then_has "  → nothing sent" 'Nothing to update'
        run contact:delete --id "$I_HANDLE"
    fi

    interactive "domain:create: invalid nameserver rejected in the prompt" \
        "Domain name|$ENTER" "Parkplatz|$ENTER" "Nameserver #1|$ENTER" "Nameserver #2|$ENTER" \
        "Add another Nameserver|bad host|$ENTER" "is not a host name|$CLEAR|$ENTER" \
        "Registrant contact handle|$ENTER" "Tech contact handle #1|$ENTER" "Add another Tech contact handle|$ENTER" \
        "Authorization info|$ENTER" "DNSSEC record|$ENTER" \
        -- domain:create --domain "$P-int1.at" --nameserver ns1.nic.at --nameserver ns2.nic.at --registrant "$C_REG" --techc "$C_TECH" --authinfo "$AUTH"
    then_has "  → authinfo masked in the CLI equivalent" "--authinfo='\*\*\*'"
    then_lacks "  → authinfo not shown" "$AUTH"

    interactive "domain:create: --parkplatz pre-selected, no nameserver prompts" \
        "Domain name|$ENTER" "Parkplatz|$ENTER" "Registrant contact handle|$ENTER" "Tech contact handle #1|$ENTER" \
        "Add another Tech contact handle|$ENTER" "Authorization info|$ENTER" "DNSSEC record|$ENTER" \
        -- domain:create --domain "$P-int2.at" --parkplatz --registrant "$C_REG" --techc "$C_TECH" --authinfo "$AUTH"
    then_has "  → --parkplatz in the CLI equivalent" "CLI: .*domain:create -n --domain=$P-int2.at --parkplatz "
    then_lacks "  → no nameserver prompt" 'Nameserver #1'

    interactive "domain:update: tick Parkplatz" \
        "Domain name|$ENTER" "Restore|$ENTER" "Registrant:|$ENTER" "Parkplatz|y|$ENTER" "Tech contact #1|$ENTER" \
        "Add another Tech contact|$ENTER" "Client status|$ENTER" "New authorization info|$ENTER" "DNSSEC record to add|$ENTER" \
        -- domain:update --domain "$P-int1.at"
    then_has "  → CLI equivalent" "CLI: .*domain:update -n --domain=$P-int1.at --parkplatz$"
    info_has "  → parking nameservers set" '^ATTR: hostName: parkplatz1.nic.at$' domain:info --domain "$P-int1.at"

    interactive "domain:update: add a tech contact and a status" \
        "Domain name|$ENTER" "Restore|$ENTER" "Registrant:|$ENTER" "Parkplatz|$ENTER" "Tech contact #1|$ENTER" \
        "Add another Tech contact|$C_ROLE|$ENTER" "Add another Tech contact|$ENTER" "Client status|clientHold|$ENTER" \
        "Add another Client status|$ENTER" "New authorization info|$ENTER" "DNSSEC record to add|$ENTER" \
        -- domain:update --domain "$P-int1.at"
    then_has "  → CLI equivalent with the changes" "CLI: .*domain:update -n --domain=$P-int1.at --addstatus=clientHold --addtechc=$C_ROLE$"
    info_has "  → status set" '^ATTR: status: clientHold$' domain:info --domain "$P-int1.at"

    interactive "domain:update: command-line changes pre-applied" \
        "Domain name|$ENTER" "Restore|$ENTER" "Registrant:|$ENTER" "Parkplatz|$ENTER" "Tech contact #1|$ENTER" \
        "Tech contact #2|$ENTER" "Add another Tech contact|$ENTER" "Client status|$ENTER" \
        "New authorization info|$ENTER" "DNSSEC record to add|$ENTER" \
        -- domain:update --domain "$P-int1.at" --delstatus clientHold
    then_has "  → CLI equivalent" "CLI: .*domain:update -n --domain=$P-int1.at --delstatus=clientHold$"

    interactive "domain:update: untick Parkplatz and enter nameservers" \
        "Domain name|$ENTER" "Restore|$ENTER" "Registrant:|$ENTER" "Parkplatz|n|$ENTER" \
        "Nameserver #1|$CLEAR|ns1.nic.at|$ENTER" "Nameserver #2|$CLEAR|ns2.nic.at|$ENTER" "Nameserver #3|$CLEAR|$ENTER" \
        "Add another Nameserver|$ENTER" "Tech contact #1|$ENTER" "Tech contact #2|$ENTER" "Add another Tech contact|$ENTER" \
        "Client status|$ENTER" "New authorization info|$ENTER" "DNSSEC record to add|$ENTER" \
        -- domain:update --domain "$P-int1.at"
    info_has "  → nameservers replaced" '^ATTR: hostName: ns2.nic.at$' domain:info --domain "$P-int1.at"
    then_lacks "  → parking nameservers gone" 'parkplatz'

    interactive "domain:check: list prompt" "Domain name|$P-int9.at|$ENTER" "Add another Domain name|$ENTER" -- domain:check
    then_has "  → checked" "$P-int9.at NO"
    interactive "message:poll: confirm prompt" "Delete messages after polling|$ENTER" -- message:poll
    interactive "domain:delete: choice prompt" "Domain name to delete|$ENTER" "When should the domain be deleted|$ENTER" \
        -- domain:delete --domain "$P-int2.at"
fi

# ===========================================================================
section "12. Cleanup"
# ===========================================================================
for d in "$D_MAIN" "$D_GLUE" "$D_SEC" "$D_PARK" "$D_EXP" "$D_CO" "$D_OR" "$D_UP" ${D_IDN_A:+"$D_IDN_A"} "$P-int1.at"; do
    run domain:delete --domain "$d" --scheduledate now
    if [ "$RC" -eq 0 ]; then pass "delete $d"; else fail "delete $d" "$OUT"; fi
done
for h in "$C_ALIAS" "$C_NOVOICE"; do
    [ -n "$h" ] && ok "delete unlinked contact $h" contact:delete --id "$h"
done

# ===========================================================================
echo
c "1" "━━ Summary ━━"
c 32 "  Passed:  $PASS"
if [ "$FAIL" -gt 0 ]; then c 31 "  Failed:  $FAIL"; else c 32 "  Failed:  0"; fi
[ "$SKIP" -gt 0 ] && c 33 "  Skipped: $SKIP"
if [ "${#KNOWN[@]}" -gt 0 ]; then
    c 35 "  Known limitations:"
    for k in "${KNOWN[@]}"; do c 35 "    ! $k"; done
fi
if [ "$FAIL" -gt 0 ]; then
    c 31 "  Failures:"
    for f in "${FAILED[@]}"; do c 31 "    ✗ $f"; done
fi
echo "  Work dir (history, logs, transcripts): $WORK"

[ "$FAIL" -eq 0 ]
