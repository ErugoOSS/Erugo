[![Pulls](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/ErugoOSS/erugo-stats/main/pulls.json)](https://github.com/ErugoOSS/Erugo/pkgs/container/erugo) [![GitHub Repo stars](https://img.shields.io/github/stars/ErugoOSS/Erugo)](https://github.com/ErugoOSS/Erugo) [![Open issues](https://img.shields.io/github/issues/ErugoOSS/Erugo)](https://github.com/ErugoOSS/Erugo/issues) [![Closed issues](https://img.shields.io/github/issues-closed/ErugoOSS/Erugo)](https://github.com/ErugoOSS/Erugo/issues?q=is%3Aissue+is%3Aclosed) [![Commits since latest release](https://img.shields.io/github/commits-since/ErugoOSS/Erugo/latest)](https://github.com/ErugoOSS/Erugo/releases/latest) [![License](https://img.shields.io/github/license/ErugoOSS/Erugo)](LICENSE)

[![Discord Banner 2](https://img.shields.io/badge/Join%20Us%20On%20Discord-8A2BE2)](https://discord.gg/M74X2wmqY8)

# Erugo

> [!IMPORTANT]
> **New pull requests are temporarily limited to maintainers.**
>
> Erugo's original maintainer (Dean) was away from the project for a long time, and in the meantime several forks have gone their own way with their own fixes and features. The Erugo team is now working through those forks to bring them back into line, so the project has a clean base to keep building from. Until that's done, only maintainers can open new pull requests. Pull requests that are already open stay open, and issues are still open to everyone.
>
> Erugo now has a team of three maintainers. Between us we'll keep up with security updates, framework and system version bumps, and regular fresh builds with new features and improvements.
>
> Thank you to everyone who has used Erugo, reported bugs and sent in fixes while things were quiet. We're grateful for your support, and for your patience while we get things in order.

**Your Self-Hosted File Sharing Platform**

Erugo is a powerful, self-hosted file-sharing platform that puts you in **complete control** of your data. Built with PHP/Laravel and a Vue.js frontend, it offers secure, customisable file-transfer capabilities through an elegant user interface.

### Why Self-Host?

#### Your Data, Your Rules

Files stay on your infrastructure. No third-party access, no data mining, no surprises.

#### Deploy Anywhere

Run on your own server, VPS, or even a Raspberry Pi. Docker makes setup a breeze.

#### Open Source Forever

MIT licensed. Inspect the code, contribute features, or fork it for your own needs.

### Support Erugo's Development

If you would like to support Erugo's development, please consider donating to the project. Your support helps me maintain and improve the software.

[![ko-fi](https://ko-fi.com/img/githubbutton_sm.svg)](https://ko-fi.com/B0B11BF8EC)

## Quick Start

You can use the example docker-compose.yaml below to run Erugo in a container.

```yaml
services:
  app:
    image: ghcr.io/erugooss/erugo:latest
    restart: unless-stopped
    volumes:
      - ./erugo-storage:/var/www/html/storage # Use a dedicated folder
    ports:
      - "9998:80"
```

The above docker-compose.yml provides a basic configuration starting point that will get Erugo up and running with a default sqlite database.

```sh
docker compose up -d
```

The image is also on Docker Hub as `wardy784/erugo`, with the same tags. If you already use that, you don't need to change anything, because every release goes to both.

### Encrypting stored files (optional)

Erugo can encrypt shared files on disk, so that a copy of the storage volume or of a backup can't be read on its own. The key is kept outside Erugo, in an environment variable.

1. Generate a key: `docker compose exec -u erugo app php artisan generate-storage-key`
2. Add it to the service and restart it:
   ```yaml
       environment:
         STORAGE_ENCRYPTION_KEY: "the-key-from-step-1"
   ```
3. Tick *Encrypt stored files* in *Settings → System → Shares*. Erugo refuses to turn it on without a valid key.
4. Optionally encrypt the files already stored: `docker compose exec -u erugo app php artisan encrypt-existing-files`. Files that are already encrypted (by Erugo or erugo-security) are checked against the key and left as they are; one that can't be read with it (another key, or damaged) is listed and the command fails, so that nothing is lost by mistake.

> **Losing the key means losing every encrypted file.** Keep a copy of it somewhere other than the server and its backups. Changing the key is the same as losing it.

Each file is encrypted with XChaCha20-Poly1305 (libsodium) in authenticated 1 MiB chunks, shortly after its share is created or it is added to a live share. Tampering, truncation and a wrong key are detected. Downloads, resumed downloads and zips of several files are decrypted as they are sent. Encrypted and plain files can sit side by side, so turning encryption on or off never breaks existing shares. Thumbnails are encrypted too.

To stop encrypting: untick the setting, run `docker compose exec -u erugo app php artisan decrypt-files`, and only then remove the key. Without the key, encrypted files can't be downloaded and an upload that looks like an Erugo-encrypted file is refused.

Not covered: the database (share names, file names, users, settings), uploads still in progress (`storage/app/uploads`, until the share is created), and the short time between a share being created, or files being added to a live share, and the files being encrypted.

To make a thumbnail or read an image's size for auto-tagging, an encrypted file is decrypted into a temp folder in the container (`/tmp/erugo_thumb_*`, `/tmp/erugo_tag_*`, readable by Erugo only), outside the storage volume, and removed as soon as it has been read. Folders a crash left behind are removed after an hour (hourly, and when the container starts). Files larger than 256 MiB are never decrypted there and get no thumbnail; set `STORAGE_ENCRYPTION_TEMP_MAX_MB` to change that.

A stored file that starts like an encrypted Erugo file is taken to be one. Uploads are wrapped so this can't happen to them, but a file uploaded before encryption was added whose content was itself an Erugo ciphertext made with the same key can't be told apart: it is sent back decrypted.

## Screenshots

![Upload Interface](.github/images/screenshots/main-screen-with-files.png)

_Effortless uploads with multiple file support, progress tracking, and folder support_

![My Shares](.github/images/screenshots/main-screen-with-password-form.png)

_Password protect your shares for extra security_

![Settings](.github/images/screenshots/main-screen-with-reverse-share-req.png)

_Invite guests to upload files to your account with a one-time reverse share token_

![image](.github/images/screenshots/login-screen-with-external-providers.png)

_Login screen with external auth provider support_

## Demo

Check out a sample share on our demo site at [demo.erugo.app/shares/tight-silence-sweet-sea](https://demo.erugo.app/shares/tight-silence-sweet-sea). While uploads are disabled on the demo, you can experience the recipient's view and download the sample file.

### Sponsored by BoxToPlay

<a href="https://www.boxtoplay.com/go/erugogithub">
  <img src="https://github.com/user-attachments/assets/4101b54c-df05-46db-8939-9ad4acb4f26f" alt="Box to Play" width="240">
</a>

BoxToPlay offers premium VPS and game servers at competitive prices. They have generously contributed server resources to support Erugo's infrastructure, for which I am deeply grateful. Explore their services at [boxtoplay.com](https://www.boxtoplay.com/go/erugogithub).


## Videos Featuring Erugo

- ["Erugo - Self-Hosted File Sharing Platform" by DB Tech](https://www.youtube.com/watch?v=zqipBHSSPm4)
- ["Ditch WeTransfer! Self-Host Erugo for Secure File Sharing with Docker" by KeepItTechie](https://www.youtube.com/watch?v=FrcBALXDIRU)

## Community Content
- [Installer Erugo avec Docker (french)](https://belginux.com/installer-erugo-avec-docker/)
- [How to Install Erugo on Your Server: Step-by-Step Guide for Secure File Sharing](https://www.linkedin.com/pulse/how-install-erugo-your-server-step-by-step-guide-secure-montinaro-yzbcf)

## Key Features

### Effortless Uploads
- Multiple file support with progress tracking
- Folder uploads that maintain structure
- Large file support with automatic resume
- Drag and drop interface

### Human-Friendly Share Links
- Generate memorable URLs like `you.com/shares/quiet-cloud-shrill-thunder`
- No more cryptic strings — easy to share and remember

### Security & Access Control
- Optional password protection for shares
- Configurable expiration dates
- Download limits per share
- Only authorized users can create shares

### Customizable Branding
- Built-in themes (light and dark modes)
- Custom themes via the web interface
- Logo and color customization
- Easy white-labeling for your organization

### Powerful Dashboard
- Track downloads and monitor activity
- Manage shares, extend expiration, or revoke access
- Easy user management with invite system

### Additional Features
- **Reverse Share** — Invite guests to upload files to your account with a one-time token
- **Email Support** — Full email support for notifications, password reset, and more
- **Interactive Setup** — User-friendly first-run configuration
- **Zero-Configuration** — Reasonable defaults out of the box
- **Automatic Cleanup** — Shares automatically deleted after expiration
- **Translations** — Fully translatable with multiple languages supported

## How It Works

1. **Upload** — Drag and drop files or select them from your device
2. **Configure** — Set optional password protection, expiration dates, and download limits
3. **Share** — Get a clean, human-readable URL to share with anyone
4. **Manage** — Track downloads, revoke access, or extend expiration dates from your dashboard

## Star History

Give this repository a star to keep track of releases and updates. Stars are also great for motivating me to keep adding features!

[![Star History Chart](https://api.star-history.com/svg?repos=DeanWard/erugo&type=Date)](https://star-history.com/#DeanWard/erugo&Date)

## Customization

As an open-source project, Erugo can be tailored to your needs:

- Customize the UI to match your brand
- Modify URL structures and authentication methods
- Extend functionality through code modifications

## Translations

Currently, the following languages are supported:
- English
- French (Thanks to [@zarev](https://github.com/zarevskaya) & [@thibdevan](https://github.com/thibdevan))
- German
- Italian
- Dutch
- Portuguese (Thanks to Distermaer)

Erugo is fully translatable. If you would like to contribute a translation, please join our [Discord server](https://discord.gg/M74X2wmqY8) and drop a message in general channel.

## Development

Erugo is a Laravel application and uses Laravel Sail to run the development environment.

Run the following commands to start the server, run migrations, and start vite in dev mode.

### Generate database
```sh
touch database/database.sqlite
chmod 666 database/database.sqlite
```

### Install laravel dependencies
```sh
composer install
npm install
sail up -d
```

### Generate .env file
```sh
cp .env.example .env
chmod 666 .env
sail artisan key:generate
sail artisan jwt:secret
```

### Run the development server
```sh
sail artisan migrate
sail artisan db:seed
npm run dev
```

## Build it yourself

To build the docker image yourself, run the following command.

```sh
docker build -t erugo:local --build-arg VERSION=local -f docker/alpine/Dockerfile .
```

`.dockerignore` keeps `.env`, `storage/` and other local files out of the image, so it is safe to build from your working copy. Official images are built and pushed by GitHub Actions when a version tag is pushed. See [RELEASING.md](RELEASING.md).

## Contributing

We welcome community contributions! Feel free to:

- Submit bug reports and feature requests
- Translate Erugo to your language
- Create pull requests
- Engage in discussions

## License

Erugo is released under the MIT License, ensuring maximum flexibility for both personal and commercial use.

---

🚀 **Ready to take control of your file sharing? Deploy Erugo in minutes and start sharing securely!**

## Disclaimer

### Intended Use
Erugo is designed for legitimate file-sharing purposes such as transferring work assets, design files, media content, and other non-sensitive data between trusted parties. It is not intended for sharing illegal, harmful, or unauthorized content.

### Administrator Responsibility
As a self-hosted application, administrators who deploy Erugo are solely responsible for:
- Compliance with all applicable local, national, and international laws
- Proper configuration and security of their instance
- Monitoring and moderating the content shared through their instance
- Implementing appropriate terms of service for their users

### No Warranty
ERUGO IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.

### Recommended Practices
We strongly recommend that administrators:
- Implement access controls to limit who can create shares
- Configure appropriate file size limits
- Set reasonable expiration periods for shares
- Regularly review system logs
- Consider implementing additional monitoring if deploying in production environments

By downloading, installing, or using Erugo, you acknowledge that you have read and understood this disclaimer.
