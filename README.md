# EPP CLI

A lightweight command-line interface for managing .at domains via the Extensible Provisioning Protocol (EPP). Built on Symfony Console and the [metaregistrar/php-epp-client](https://github.com/metaregistrar/php-epp-client) library, it provides 16 commands for domain and contact operations against the nic.at registry.

Distributable as a single PHAR file or a **static self-contained binary** (no PHP installation required) for macOS and Linux.

## Requirements

For running from source: PHP 8.2+ with extensions `openssl`, `dom`, `mbstring`.

The static binary has **zero dependencies** — it embeds PHP and all extensions.

## Installation

### Static binary (recommended)

Download the binary for your platform from the [releases page](../../releases):

| Platform | File |
|---|---|
| Linux x86_64 | `epp-cli-linux-x86_64` |
| Linux ARM64 | `epp-cli-linux-aarch64` |
| macOS Apple Silicon | `epp-cli-macos-aarch64` |

```bash
chmod +x epp-cli-linux-x86_64
./epp-cli-linux-x86_64 server:hello
```

### As PHAR

Download `epp-cli.phar` from the releases page (requires PHP 8.2+ on the system):

```bash
php epp-cli.phar server:hello
```

### From source

```bash
git clone <repository-url>
cd epp-cli
composer install
cp .env.example .env
```

All variants load `.env` from the current working directory.

## Building

### PHAR only

```bash
composer install --no-dev
vendor/bin/box compile
# produces build/epp-cli.phar
```

### Static binary (current platform)

Uses [static-php-cli](https://github.com/crazywhalecc/static-php-cli) to compile a PHP micro runtime, then combines it with the PHAR into a single executable.

```bash
./build-static.sh
# produces build/epp-cli-{os}-{arch}
```

Override PHP version: `SPC_PHP_VERSION=8.3 ./build-static.sh`

The first build downloads and compiles PHP from source — expect 10-30 minutes depending on your machine. Subsequent builds reuse cached sources.

### CI/CD

Push a `v*` tag to trigger the GitHub Actions workflow, which builds the PHAR and static binaries for all platforms (linux-x86_64, linux-aarch64, macos-aarch64) and attaches them to a GitHub release. You can also trigger the workflow manually from the Actions tab.

## Configuration

Add your EPP credentials to `.env` in the working directory:

```env
EPP_HOST=epp.nic.at
EPP_PORT=700
EPP_USERNAME=your-username
EPP_PASSWORD=your-password
EPP_TIMEOUT=10
EPP_LOG_DIR=
```

| Variable | Default | Description |
|---|---|---|
| `EPP_HOST` | `epp.nic.at` | EPP server hostname |
| `EPP_PORT` | `700` | EPP server port |
| `EPP_USERNAME` | | Registry username |
| `EPP_PASSWORD` | | Registry password |
| `EPP_TIMEOUT` | `10` | Connection timeout in seconds |
| `EPP_LOG_DIR` | | Directory for EPP XML logs (disabled when empty) |

The connection mode is detected automatically. Remote servers (such as `epp.nic.at`) always require TLS with certificate verification. For local servers (`localhost`, loopback, private and link-local addresses) the CLI tries verified TLS, then TLS without verification, then unencrypted TCP, and uses the first one that answers with an EPP greeting. With `-v` the CLI notes (on stderr) when a local server was reached without verified TLS. Network errors such as DNS failures or refused connections stop probing immediately. The mode that worked for a local server is remembered in `~/.cache/epp-cli/connection-modes.json` (or under `$XDG_CACHE_HOME`) and tried first next time, so later runs connect on the first attempt; if it stops working, the CLI probes again. Delete the file to start over, e.g. after installing a valid certificate on the local server.

## Usage

Run without arguments for an interactive command picker:

```bash
php bin/epp
```

All EPP commands support `--logdir` (per-call log directory override), and all except `server:hello` (an EPP hello has no transaction) support `--cltrid` (client transaction ID, 4-64 chars).

### Interactive and non-interactive mode

Commands are **interactive by default**: they prompt for every field, pre-filled with the values given on the command line (update commands fall back to the current registry values). Secrets are entered hidden; press Enter to keep a value given on the command line.

With `-n` / `--no-interaction` (or when stdin is not a terminal) commands use **only the command-line options**: nothing is prompted, and missing required options are reported as an error. Use this mode for scripts.

### Command history

Every executed command, interactive or not, is appended to `.epp-cli.history` in the current directory as its replayable non-interactive equivalent, with a timestamp and exit code. Secrets (`--authinfo`, `--newpassword`) are masked as `***`. Interactive runs also print that equivalent as a `CLI:` line.

```
# 2026-12-22 14:05:31 +01:00 (exit 0)
php bin/epp domain:update -n --domain=example.at --addns=ns3.example.at --authinfo='***'
```

### Server

```bash
# Test connection and server capabilities
php bin/epp server:hello
php bin/epp server:hello --lang=en --ver=1.0

# Change EPP password
php bin/epp password:change --newpassword=mynewpass123

# Poll server messages
php bin/epp message:poll
php bin/epp message:poll --delete-after-poll
```

### Domains

```bash
# Check availability
php bin/epp domain:check --domain=example.at
php bin/epp domain:check --domain=one.at --domain=two.at

# Get domain info
php bin/epp domain:info --domain=example.at

# Create domain
php bin/epp domain:create \
  --domain=example.at \
  --nameserver=ns1.example.com \
  --nameserver=ns2.example.com/1.2.3.4 \
  --registrant=REG001 \
  --techc=TECH001 \
  --authinfo='s3cretAuth!'

# Create a domain on the nic.at parking nameservers (parkplatz1-3.nic.at)
php bin/epp domain:create --domain=example.at --parkplatz \
  --registrant=REG001 --techc=TECH001 --authinfo='s3cretAuth!'

# Update domain (add/remove nameservers, contacts, statuses, DNSSEC)
php bin/epp domain:update --domain=example.at --addns=ns3.example.com
php bin/epp domain:update --domain=example.at --restore
php bin/epp domain:update --domain=example.at --delsecdns-all

# Move a domain to the parking nameservers (replaces all current nameservers)
php bin/epp domain:update --domain=example.at --parkplatz

# Delete domain
php bin/epp domain:delete --domain=example.at --scheduledate=now

# Withdraw domain
php bin/epp domain:withdraw --domain=example.at --deletezone
```

### Contacts

```bash
# Get contact info
php bin/epp contact:info --id=CONTACT001

# Create contact
php bin/epp contact:create \
  --name="Jane Doe" \
  --street="Main Street 1" \
  --city=Vienna \
  --postalcode=1010 \
  --country=AT \
  --email=jane@example.at \
  --type=privateperson

# Create contact and capture the handle for scripting
HANDLE=$(php bin/epp contact:create \
  --name="Jane Doe" \
  --street="Main Street 1" \
  --city=Vienna \
  --postalcode=1010 \
  --country=AT \
  --email=jane@example.at \
  --type=privateperson \
  --output-handle-only -n)
php bin/epp domain:create -n --domain=example.at --registrant=$HANDLE --techc=$HANDLE \
  --nameserver=ns1.example.at --nameserver=ns2.example.at --authinfo='Secret!123'

# Update contact (only changed fields are sent)
php bin/epp contact:update --id=CONTACT001 --email=new@example.at

# NIS2: create a contact with State/Province and a verification report
php bin/epp contact:create \
  --name="Jane Doe" \
  --street="Main Street 1" \
  --city=Vienna \
  --sp=Wien \
  --postalcode=1010 \
  --country=AT \
  --email=jane@example.at \
  --type=privateperson \
  --verification-report-result=success \
  --verification-report-date=2026-01-15T10:30:00Z \
  --verification-report-method="ID document check" \
  --verification-report-reference=REF-123 \
  --verification-report-agent="Verification Agent"

# NIS2: submit a verification report without changing the contact
# (nic.at requires method, reference and agent in every report)
php bin/epp contact:update --id=CONTACT001 \
  --verification-report-result=success \
  --verification-report-date=2026-01-15T10:30:00Z \
  --verification-report-method="Video identification" \
  --verification-report-reference=REF-124 \
  --verification-report-agent="Verification Agent"

# Delete contact
php bin/epp contact:delete --id=CONTACT001
```

### Transfers

```bash
# Query transfer status
php bin/epp domain:transfer-query --domain=example.at

# Request transfer
php bin/epp domain:transfer-request --domain=example.at --authinfo=secret

# Cancel transfer
php bin/epp domain:transfer-cancel --domain=example.at
```

## Output Format

Commands output structured lines for machine parsing:

```
SUCCESS: 1000
ATTR: name: example.at
ATTR: clTRID: abc-12345
ATTR: svTRID: srv-54321
```

Failed operations return a non-zero exit code:

```
FAILED: 2303
Domain info failed: Object does not exist
```

## Logging

Set `EPP_LOG_DIR` in `.env` or pass `--logdir=/path/to/logs` to any command. Log files are named by date (`2026-03-01.log`) and contain the raw EPP XML request/response exchange.
