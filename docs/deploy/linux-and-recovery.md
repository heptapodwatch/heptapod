---
title: Linux setups and install recovery
description: Fresh VPS prerequisites, other Linux distributions, rootless Docker, SELinux, and recovering a failed or stopped installation.
---

The hosted one-line installer is tested on Ubuntu and Debian and can install Docker for you with `--install-docker`. Use this page if you install Docker manually, run another Linux distribution, use rootless Docker or SELinux, or need to recover an interrupted first install. For the main installation steps, see the [install guide](./operations.md).

## Fresh VPS prerequisites

Before installing Heptapod manually on Ubuntu or Debian, make sure the server has:

- `amd64` (`x86_64`) or `arm64` (`aarch64`) architecture
- At least **12 GiB free** on the Docker filesystem (6 GiB for images and 6 GiB for backup headroom)
- Inbound TCP ports **80** and **443** open in your firewall (unless installing behind an existing reverse proxy with `--behind-proxy`)

For a Git checkout (or if you prefer to install Docker yourself before running the installer), install Docker Engine and the Compose plugin from [Docker's apt repository](https://docs.docker.com/engine/install/ubuntu/):

```sh
sudo apt-get update
sudo apt-get install -y ca-certificates curl git jq openssl
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" | sudo tee /etc/apt/sources.list.d/docker.list > /dev/null
sudo apt-get update
sudo apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
sudo systemctl enable --now docker
sudo usermod -aG docker "$USER"
```

Docker group membership grants root-equivalent access. Log out and back in, then verify access in the new session:

```sh
docker ps
```

- Continue only once `docker ps` succeeds without `sudo`.
- Docker Compose **v5** is required (verified up to 5.7.0). `docker compose config --help` must list `--environment`; the installer checks this before writing `.env.prod`.
- To unpack and install a release bundle manually without Git, see the [release export instructions](./operations.md#install-a-release-export-without-git).

## Other Linux distributions

The one-line installer runs on other Linux distributions once Docker Engine and Compose v5 are installed, and prints a notice that the distribution is not tested. Do not pass `--install-docker` outside Ubuntu and Debian, because that flag uses Docker's apt repository.

Requirements:

- An `amd64` (`x86_64`) or `arm64` (`aarch64`) server
- Docker Engine with Docker Compose v5 (`config --environment` supported)
- `bash`, `curl`, `tar`, `gzip`, `awk`, `grep`, `sed`, `openssl`, and `jq`
- `coreutils` (`sha256sum`, `df`, `sync`), `findutils` (`find`, `xargs`), and `flock` (`util-linux`)
- `git` (for the Git checkout path)
- Host ports 80 and 443 free (or install with `--behind-proxy`)

Install Docker Engine for your distribution from [Docker's install guide](https://docs.docker.com/engine/install/), start it, and verify both versions:

```sh
sudo systemctl enable --now docker
sudo docker version
sudo docker compose version
```

`docker compose version` must report version 5.

Then install using either path (add `--without-browser` on a 4 GB server):

- **Hosted one-line installer** into `/opt/heptapod` (as root):

    ```sh
    curl -fsSL https://heptapod.watch/install.sh | sudo bash -s -- --domain monitor.example.com --owner-email you@example.com
    ```

- **Git checkout** into `$HOME/heptapod` (as a user in the `docker` group; replace `vX.Y.Z` with the current tag from the [releases page](https://github.com/heptapodwatch/heptapod/releases)):

    ```sh
    RELEASE_TAG='vX.Y.Z'
    git clone --depth 1 --branch "$RELEASE_TAG" https://github.com/heptapodwatch/heptapod.git "$HOME/heptapod" && cd "$HOME/heptapod" && ./scripts/install.sh --domain monitor.example.com --owner-email you@example.com
    ```

### Rootless Docker, SELinux, and Podman

- **Rootless Docker:** Use the Git checkout path as the user running Docker, without `sudo`. Rootless Docker cannot publish ports below 1024 by default, so pass `--behind-proxy --port 8380` and terminate HTTPS in your own reverse proxy (see the [install guide](./operations.md)). Set `TRUSTED_PROXIES` in `.env.prod` to the Docker network subnets printed by the installer, because the peer address the app sees for your proxy can change when containers are recreated.
- **SELinux:** The shipped production configuration uses named Docker volumes rather than host bind mounts, so no host-directory relabeling is needed. If you add custom bind mounts, label them for container access instead of disabling SELinux.
- **Podman:** Use Docker Engine rather than Podman for production installations. Podman can report multiple digests for a single release image, which causes the installer to refuse image pinning.

## Recover a failed first install

If a first installation fails before Heptapod starts, the installer prints a recovery block ending in `# END INSTALL RECOVERY`.

1. Fix the reported image-access, network, or port error.
2. Paste and run the complete recovery block. It pins the verified release images, starts the services, and creates the first Owner.

:::caution
Do not run a plain `docker compose up` instead. Until release images are pinned in `.env.prod`, the production Compose defaults pull the moving `:main` tag.
:::

Rerunning the installer while no release image is pinned prints the same recovery block without starting services. If you prefer a clean restart on a fresh server with no real data yet, remove the partial containers and volumes before running the installer again.

## Start a stopped installation

On a stopped installation that already has pinned images in `.env.prod`, rerunning the installer validates `.env.prod` and prints the explicit start commands below instead of starting services itself.

Run from `/opt/heptapod` with `sudo` (or `$HOME/heptapod` without `sudo` on a Git checkout). Run the Owner creation command only after the services report healthy:

```sh
sudo sh -ec '. ./scripts/worker-memory-preflight.sh; require_worker_memory'
sudo docker compose --env-file .env.prod up -d --wait
sudo docker compose --env-file .env.prod exec -T app php artisan heptapod:user:create-owner --email=you@example.com --if-missing --no-interaction
sudo sh -ec '. ./scripts/lifecycle-lock.sh; start_host_agent docker compose --env-file .env.prod'
```

The last command starts the agent that measures this server for **System → Server**. If it cannot start, it prints one warning and leaves the other services as they are.

On a running installation, rerunning the installer validates `.env.prod`, lists any newly appended default keys, and prints the `./scripts/upgrade.sh` command.
