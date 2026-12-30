# Read-only VPS diagnostics over SSH

This integration does **not** deploy code or modify the database. GitHub Actions can only invoke the fixed diagnostics script through a forced SSH command.

## 1. Create a dedicated account and install the script on the VPS

Run as root on the VPS after reviewing `ops/vps-diagnostics.sh`:

```bash
useradd --create-home --shell /bin/bash --user-group dimensi-check
install -o root -g root -m 0755 ops/vps-diagnostics.sh /usr/local/sbin/dimensi-vps-diagnostics
```

Create the authorized-keys directory:

```bash
install -d -o dimensi-check -g dimensi-check -m 0700 /home/dimensi-check/.ssh
install -o dimensi-check -g dimensi-check -m 0600 /dev/null /home/dimensi-check/.ssh/authorized_keys
```

Add the generated **public** key as one line in that file, prefixed with these restrictions (replace the placeholder with the actual public key):

```text
command="/usr/local/sbin/dimensi-vps-diagnostics",no-port-forwarding,no-agent-forwarding,no-X11-forwarding,no-pty ssh-ed25519 REPLACE_WITH_PUBLIC_KEY github-actions-vps-diagnostics
```

The account has no sudo rights. The SSH key is forced to run one fixed, read-only script; arbitrary commands and interactive shells are not available through that key.

## 2. Configure GitHub Actions secrets

In repository Settings → Secrets and variables → Actions, add:

- `VPS_SSH_HOST`: VPS hostname or IP
- `VPS_SSH_PORT`: SSH port (usually 22)
- `VPS_SSH_USER`: `dimensi-check`
- `VPS_SSH_KEY`: private key matching the public key installed above
- `VPS_SSH_KNOWN_HOSTS`: verified host-key line for this VPS

Generate the key pair on a trusted local computer, not in the repository. Verify the VPS host-key fingerprint through the VPS console/provider before saving the known-hosts line. Never put private keys or passwords in chat, commits, workflow logs, or repository files.

## 3. Run

After this workflow is merged and the VPS account/secrets are configured, open Actions → **VPS diagnostics (read-only)** → Run workflow.

The workflow is manual-only. It does not run on pushes, pull requests, or schedules. It reports basic host, resource, service, PHP, Nginx configuration, and document-root status. It intentionally does not print environment files, database credentials, customer data, or application logs.

## Security notes

- Do not add this key to root.
- Do not grant the account sudo access.
- Do not remove the forced-command restriction.
- Keep the workflow manual-only and review changes to the diagnostics script before merging.
- This workflow does not provide an unrestricted interactive SSH session to ChatGPT.
