# Releasing Erugo

Releases are built by GitHub Actions (`.github/workflows/release.yml`). Pushing a version tag builds the image for amd64 and arm64, pushes it to Docker Hub as `wardy784/erugo` and to GitHub Container Registry as `ghcr.io/erugooss/erugo`, starts the amd64 image to check it boots and shows the right version, then opens a draft GitHub release.

## One-time setup

The Docker Hub token is kept in a GitHub environment called `release`, not in the repository's own secrets. Anyone with write access can push a workflow to a branch, and repository secrets are given to every workflow that runs in the repo. Environment secrets are only given to a job that names the environment, from a ref the environment allows, after a reviewer approves it.

1. **Docker Hub token.** On Docker Hub, go to Account settings > Personal access tokens > Generate new token. Give it a description such as `erugo-github-release`, an expiry, and the Read & Write scope (not Delete). Copy it; Docker Hub only shows it once. A personal access token works for every repository under the account, not just `wardy784/erugo`.
2. **Environment.** In the GitHub repo, go to Settings > Environments > New environment and call it `release`. Then:
   - Tick **Required reviewers** and add yourself. Leave **Prevent self-review** off if you're the only reviewer, or you won't be able to approve your own releases.
   - Under **Deployment branches and tags**, choose **Selected branches and tags**, then **Add deployment branch or tag rule**, set the type to **Tag** and the pattern to `v*`.
   - Under **Environment secrets**, add `DOCKERHUB_USERNAME` (`wardy784`) and `DOCKERHUB_TOKEN` (the token from step 1).
3. **Tag ruleset.** Go to Settings > Rules > Rulesets > New ruleset > New tag ruleset. Name it `release tags`, set enforcement to **Active**, add the **Repository admin** role under **Bypass list**, add the target `v*` under **Target tags**, and tick **Restrict creations**, **Restrict updates** and **Restrict deletions**. Only repo admins and org owners can then create or move a version tag.
4. **Repository secrets.** Make sure there's no `DOCKERHUB_USERNAME` or `DOCKERHUB_TOKEN` under Settings > Secrets and variables > Actions > Repository secrets. If there is, delete it.
5. **GHCR package.** GHCR needs no secret, because the build job logs in with the workflow's own `GITHUB_TOKEN`. The first release creates the package and links it to this repo. New packages can start out private, so after that first release open the `erugo` package under the ErugoOSS organisation's Packages tab, and if it isn't public, go to Package settings > Change visibility and make it public. Until then, nobody else can pull from GHCR.

   If the package was first created some other way, for example by pushing by hand as described under "Manual fallback" below, the workflow can't push to it. The push fails with `denied: permission_denied: write_package`. To fix it, open the package, go to Package settings > Manage Actions access, add `ErugoOSS/Erugo` and give it the Write role. A package that's only linked to the repo through the `image.source` label isn't enough.
6. **Roles.** Anyone with the Admin role on the repo, and any org owner, can change environments and rulesets, so give other maintainers Write or Maintain, not Admin.

## Cutting a release

1. Make sure `main` has everything you want and the Tests workflow is green.
2. Tag the commit on `main` and push the tag:

   ```sh
   git checkout main
   git pull
   git tag v0.3.0
   git push origin v0.3.0
   ```

3. Open the Release run in the Actions tab. It waits at **Build and push** with "Review deployments". Check the run is for the tag you pushed, then approve it. When it finishes, Docker Hub and GHCR both have `0.3.0`, `0.3`, `0`, `latest` and `sha-<commit>`.
4. Open the draft release on GitHub and write the notes. Add a `<!-- discord ... -->` comment if you want a message in Discord (see below), then publish it.
5. Open the Announce release run in the Actions tab. It waits at **Post to Discord** with "Review deployments". Approve it and the announcement goes out.

The version shown in the app comes from the tag, without the leading `v`.

## Announcing on Discord

Publishing a full release runs `.github/workflows/discord-release.yml`, which posts an embed to the release channel in the Erugo Discord with the version and a link to the release. Pre-releases aren't announced.

To add a message under the title, put a hidden comment anywhere in the release notes. GitHub doesn't show it on the release page:

```markdown
<!-- discord
Two-factor sign-in is here, with TOTP apps and passkeys.
Also fixes the upload stall on slow connections.
-->
```

Discord's markdown is simpler than GitHub's. Bold, italics, links, inline code and simple lists work, but tables and images don't, so write this for Discord rather than pasting the GitHub notes in. Anything over about 4000 characters is cut off. Mentions such as `@everyone` are posted as plain text and don't ping anyone.

To publish a release without announcing it, put `<!-- discord: skip -->` in the notes. The run then finishes without asking for approval.

To post an announcement again, for example if the first one failed, go to Actions > Announce release > Run workflow, choose the tag under **Use workflow from** and enter the same tag. It reads the notes as they are now, so you can fix the comment first.

### Setup

The webhook URL is kept in a GitHub environment called `discord`, for the same reason the Docker Hub token is kept in `release`. Anyone who has the URL can post to the channel.

1. **Webhook.** In Discord, open the release channel's settings (the gear next to its name), go to Integrations > Webhooks > New Webhook, give it a name and avatar, check the channel, save, then click **Copy Webhook URL**.
2. **Environment.** In the GitHub repo, go to Settings > Environments > New environment and call it `discord`. Tick **Required reviewers** and add yourself, and add a deployment tag rule for `v*`, the same as `release`. Under **Environment secrets**, add `DISCORD_WEBHOOK_URL` with the URL from step 1.

If the URL leaks, delete the webhook in Discord, make a new one and update the secret.

## Release candidates

Tag with a suffix after a hyphen, for example `v0.3.0-rc.1`. The workflow pushes only `0.3.0-rc.1` and `sha-<commit>`. It does not touch `latest`, `0.3` or `0`, so people on those tags are not moved onto the candidate. The draft GitHub release is marked as a pre-release.

## Re-running a release

If a run fails part way, open it in the Actions tab and use "Re-run failed jobs".

To build a tag again from scratch, go to Actions > Release > Run workflow, choose the tag under **Use workflow from** (switch the dropdown to Tags), and enter the same tag, for example `v0.3.0`. The tag must already exist. Runs started from a branch are refused by the release environment. You'll need to approve the run as usual. A plain release moves `latest`, `X.Y` and `X` to the new build, so only re-run the newest release this way. If a draft or published GitHub release already exists for the tag, it is left alone.

## Manual fallback

If Actions is unavailable, build from the tag on a machine with Docker Buildx. `git archive` keeps the build to committed files only.

```sh
git fetch --tags
docker buildx create --name mybuilder --driver docker-container --bootstrap 2>/dev/null || true
docker login
docker login ghcr.io

git archive v0.3.0 | docker buildx build --builder mybuilder \
  --platform linux/amd64,linux/arm64 \
  -f docker/alpine/Dockerfile \
  --build-arg VERSION=0.3.0 \
  -t wardy784/erugo:0.3.0 \
  -t wardy784/erugo:0.3 \
  -t wardy784/erugo:0 \
  -t wardy784/erugo:latest \
  -t ghcr.io/erugooss/erugo:0.3.0 \
  -t ghcr.io/erugooss/erugo:0.3 \
  -t ghcr.io/erugooss/erugo:0 \
  -t ghcr.io/erugooss/erugo:latest \
  --label org.opencontainers.image.source=https://github.com/ErugoOSS/Erugo \
  --push -
```

`docker login ghcr.io` takes your GitHub username and a classic personal access token with the `write:packages` scope as the password. The `image.source` label links the GHCR package to this repo, which the workflow does for you.

`VERSION` is the real version, the same as the tag without the `v`. For a release candidate, push only the exact version tag and leave out `0.3`, `0` and `latest`.
