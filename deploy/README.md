# Deploying the Rezlify API (AWS Lightsail)

One Ubuntu server runs everything for the API:

| Part | What it does |
|---|---|
| Nginx + PHP 8.4 | The API at `https://api.rezlify.com` |
| PostgreSQL | The database (only reachable from the server itself) |
| Reverb (Supervisor) | Live chat, typing, read receipts, call signalling, on the same domain under `/app` |
| Queue workers (Supervisor) | Emails and other background jobs |
| Cron | The scheduler: expires unpaid orders, auto-releases payments, retries payouts |
| Certbot | Free HTTPS certificate, renewed automatically |

We start in **staging** mode: the real server, but with fake payments and fake ID checks, so you can test everything
on your phone. Switch to production when VFD and Dojah are connected (step 10).

---

## 1. Put the code on GitHub

If it isn't already, push `rezlify-api` to a **private** GitHub repository. Check `.gitignore` includes `.env` and `/vendor`.

## 2. Create the server

In Lightsail, **Create instance**:

- Platform **Linux**, blueprint **OS Only → Ubuntu 24.04 LTS**
- Region: the closest one to Nigeria that Lightsail offers you
- Plan: **2 GB RAM** or more (PHP, PostgreSQL, Reverb and the queue all run here)
- Name: `rezlify-api`

Then:

- **Networking → Create static IP** and attach it to the instance (so the address never changes).
- **Networking → IPv4 Firewall**: keep SSH (22), add **HTTP (80)** and **HTTPS (443)**. Lightsail's firewall is separate from the
  server's own, and both must allow them.

## 3. Point `api.rezlify.com` at it

In Namecheap → Domain List → rezlify.com → **Advanced DNS**, add:

| Type | Host | Value | TTL |
|---|---|---|---|
| A Record | `api` | your static IP | Automatic |

Check it's working (can take a few minutes): `ping api.rezlify.com` should show your static IP.
(The website's own DNS comes in the Vercel step.)

## 4. Get the code onto the server

Connect with Lightsail's **Connect using SSH** button (or your own SSH key), then:

```bash
# A key so the server can read your private repo
ssh-keygen -t ed25519 -C "rezlify-server" -N "" -f ~/.ssh/id_ed25519
cat ~/.ssh/id_ed25519.pub
```

Copy the line it prints. In GitHub → your repo → **Settings → Deploy keys → Add deploy key**, paste it, leave
"write access" **off**, save. Then:

```bash
sudo mkdir -p /var/www/rezlify-api && sudo chown ubuntu /var/www/rezlify-api
git clone git@github.com:YOUR-GITHUB-NAME/rezlify-api.git /var/www/rezlify-api
cd /var/www/rezlify-api
```

## 5. Install everything (one time, ~5 minutes)

```bash
sudo bash deploy/server-setup.sh
```

It prints a **database password** at the end. Copy it for the next step.
Then log out and back in (so your user joins the web server's group).

## 6. Settings (`.env`)

```bash
cd /var/www/rezlify-api
cp deploy/env.production.example .env
composer install --no-dev --optimize-autoloader
php artisan key:generate

# Secrets to paste into .env:
echo "API_PROXY_KEY=$(openssl rand -hex 32)"
echo "REVERB_APP_KEY=$(openssl rand -hex 16)"
echo "REVERB_APP_SECRET=$(openssl rand -hex 16)"

nano .env
```

Fill in `DB_PASSWORD`, `API_PROXY_KEY`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `RESEND_API_KEY`, `GOOGLE_CLIENT_ID`.
Save with **Ctrl+O, Enter, Ctrl+X**. Keep `API_PROXY_KEY` and `REVERB_APP_KEY`: the website needs them in the Vercel step.

```bash
sudo rm /root/rezlify-db-password.txt
chmod 640 .env && sudo chown ubuntu:www-data .env
```

## 7. Nginx and HTTPS

```bash
sudo cp deploy/nginx/api.rezlify.com.conf /etc/nginx/sites-available/api.rezlify.com
sudo ln -sf /etc/nginx/sites-available/api.rezlify.com /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx

sudo certbot --nginx -d api.rezlify.com --redirect --agree-tos -m YOUR-EMAIL
```

## 8. First deploy, data and your admin account

```bash
bash deploy/deploy.sh

# States, cities and categories (not the demo ads)
php artisan db:seed --class=StateCitySeeder --force
php artisan db:seed --class=CategorySeeder --force
```

Sign up on the website once it's live (Vercel step), then make yourself admin:

```bash
php artisan rezlify:staff YOUR-EMAIL --role=admin
```

## 9. Background workers

```bash
sudo cp deploy/supervisor/rezlify.conf /etc/supervisor/conf.d/rezlify.conf
sudo supervisorctl reread && sudo supervisorctl update
sudo supervisorctl status
```

You should see `rezlify-queue_00`, `rezlify-queue_01` and `rezlify-reverb` all **RUNNING**.

## Check it works

```bash
curl -s https://api.rezlify.com/api/catalog/categories | head -c 300   # JSON with categories
sudo supervisorctl status                                              # 3 RUNNING
tail -n 50 storage/logs/laravel-$(date +%F).log                        # no errors
```

---

## Putting new code live (every time)

On your Mac: commit and push to GitHub. On the server:

```bash
cd /var/www/rezlify-api && bash deploy/deploy.sh
```

It pulls the code, installs packages, runs migrations, refreshes caches and restarts the workers and Reverb. The site
shows a short "back soon" message for a few seconds while it runs.

## 10. Going properly live (later)

When the VFD integration is done and you have live Dojah keys, in `.env`:

```
APP_ENV=production
PAYMENT_PROVIDER=vfd
IDENTITY_PROVIDER=dojah
DOJAH_APP_ID=…
DOJAH_SECRET_KEY=…
```

then `php artisan optimize`. The Simulate payment button and fake ID checks stop working in production; that's intended.

## If something's wrong

| Problem | Look at |
|---|---|
| 500 errors | `storage/logs/laravel-YYYY-MM-DD.log` |
| Emails not arriving | `storage/logs/queue.log`, `php artisan queue:failed` |
| Chat not live | `storage/logs/reverb.log`, `sudo supervisorctl status` |
| 502 Bad Gateway | `sudo systemctl status php8.4-fpm`, `sudo tail /var/log/nginx/error.log` |
| Unpaid orders not expiring | `cat /etc/cron.d/rezlify`, `php artisan schedule:list` |

## Backups

In Lightsail → your instance → **Snapshots**, turn on **automatic daily snapshots**. That backs up the whole server,
database and photos included.

## Automatic deploys (GitHub Actions)

Every push to `main` runs the tests on GitHub. If they pass, GitHub logs into the server and runs
`deploy/deploy.sh`, then checks the API answers. If a test fails, nothing is deployed.
Watch it in GitHub → your repo → **Actions**. To deploy by hand: Actions → **Test and deploy** → **Run workflow**.

One-time setup:

1. On the server, make a key just for GitHub and allow it to log in:
   ```bash
   ssh-keygen -t ed25519 -C "github-actions" -N "" -f ~/.ssh/github_actions
   cat ~/.ssh/github_actions.pub >> ~/.ssh/authorized_keys
   cat ~/.ssh/github_actions   # the PRIVATE key: copy all of it, including the BEGIN/END lines
   ```
2. In GitHub → repo → **Settings → Secrets and variables → Actions → New repository secret**, add:
   - `SSH_HOST` = the server's static IP
   - `SSH_USER` = `ubuntu`
   - `SSH_PRIVATE_KEY` = the private key from step 1
3. Delete the private key from the server (GitHub has it now; the public half stays in authorized_keys):
   ```bash
   rm ~/.ssh/github_actions
   ```

To stop GitHub deploying, remove its line from `~/.ssh/authorized_keys` on the server.
