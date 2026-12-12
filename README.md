# 📬 mailmm-service — Temporary Email Platform

A **full-stack service** for creating disposable email addresses and receiving messages. The frontend uses **Vue 3, Pinia, and TypeScript**. The backend runs on **Laravel and PostgreSQL**, with **Postfix** for incoming mail and **Laravel Reverb** for live inbox updates.

The service is live at **[mailmm.my](https://mailmm.my/)**.

---

## ✨ Features

- 📧 Generate a disposable email address that lasts 24 hours
- 📩 Receive and view emails in real time and download attachments
- 🔄 Switch to a new address when you no longer need the old inbox
- 🎨 Responsive inbox built with Vue 3
- 🌐 Switch between Russian and English on the public inbox, About and Help pages
- 👁️ Reveal the mailbox domain when needed or copy the complete address while it stays blurred
- 🔑 Create permanent mailboxes and manage domains from the admin panel
- 📨 Forward an archived message or automatically redirect new mail from a permanent mailbox
- 🐳 Dockerized deployment on Ubuntu

---

## 🗂 Tech Stack

**Frontend**

- Vue 3 (Composition API)
- Pinia (state management)
- TypeScript and Vite

**Backend**

- Laravel 13 on PHP 8.4
- PostgreSQL
- Postfix (incoming SMTP)
- WebSockets (Laravel Reverb)
- Nginx and Docker Compose on Ubuntu

---

## 📁 Project Structure

- `app/` — Laravel core application code
- `public/` — public entry point and Vite build output
- `resources/` — Vue application, styles, and server-rendered views
- `routes/` — Laravel routes
- `deploy/` — environment setup, PostgreSQL initialization, and Postfix configuration

---

## 🚀 Getting Started

Install Docker with the Compose plugin and `just` 1.44 or newer. Check your version with `just --version`. [Install just for your platform](https://just.systems/man/en/packages.html).

```bash
git clone https://github.com/s1wos/mailmm.git
cd mailmm
just init
```

`just init` creates `.env`, generates credentials, builds the images, and starts the services. After setup, run `just` to start the project. The same commands work in PowerShell on Windows and in a terminal on Linux or macOS.

If PowerShell and WSL share a checkout, run the first `just init` from WSL so your Linux user owns `.env`.

| Action | Command |
| --- | --- |
| Check service status | `just ps` |
| View SMTP logs | `just logs smtp` |
| Run an Artisan command | `just exec app php artisan about` |
| Stop the project | `just down` |
| Run another Compose command | `just compose config --services` |
| List available commands | `just --list` |

Open the [local inbox](http://localhost:8080/). To test mail delivery, send a message to the address shown in the inbox through the local SMTP server at `127.0.0.1:2525`.

---

## 📋 Roadmap

- [x] Disposable email generation
- [x] Real-time inbox updates with WebSockets
- [x] PostgreSQL integration
- [x] Dockerized deployment
- [x] Custom domain support
- [x] Email forwarding
- [x] Route web traffic through Cloudflare and restrict direct access to the web application
- [ ] Prevent public DNS records from revealing the web origin's IP address
- [x] Support Russian and English in the public interface
- [ ] Extend language selection to the account and admin panels
- [x] Blur the mailbox domain and hide domain choices until explicitly revealed
- [x] Mask mailbox domains in the account and admin panels
- [x] Generate a test address for a saved domain and look up its messages in the archive
- [x] Check MX records for a saved domain from the admin panel

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
