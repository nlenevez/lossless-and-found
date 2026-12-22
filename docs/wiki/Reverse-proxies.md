# Reverse proxies

A reverse proxy is a web server that takes visitors' requests and passes them on to Lossless and Found. You may already have one that looks after HTTPS certificates for several services.

```mermaid
flowchart LR
  B["Browser or app"] -->|"https"| P["Reverse proxy<br>music.example.com"]
  P -->|"http"| N["Lossless and Found's nginx"]
  N --> T["Lossless and Found"]
```

Lossless and Found still needs its own nginx behind the proxy.

You set up both ends: the proxy sends each visitor's address along, and Lossless and Found is told to believe it. Without the second part, every visitor seems to come from the proxy, and a few wrong passwords from one person can lock everyone out.

## 1. Set up the proxy

The examples pass requests to Lossless and Found at `192.0.2.10`. Use your own server's address.

**Caddy** needs nothing more than this:

```text
music.example.com {
    reverse_proxy 192.0.2.10:80
}
```

**nginx**, inside the `server` block that has the certificate:

```nginx
location / {
    proxy_pass http://192.0.2.10;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_buffering off;
    proxy_read_timeout 300s;
}
```

`proxy_buffering off` lets songs start straight away, and the longer timeout keeps a paused song from being cut off.

**Any other proxy** works if it keeps the `Host` name and sends `X-Forwarded-For`.

## 2. Tell Lossless and Found about it

On Lossless and Found's server, using your proxy's address in place of `192.0.2.5`:

1. In `/var/www/laf/config/config.php`:

   ```php
   'base_url' => 'https://music.example.com',
   'trusted_proxies' => ['192.0.2.5'],
   ```

   You can also give a range, such as `'172.18.0.0/16'` for a Docker network.

2. In `/etc/nginx/nginx.conf`, remove the `#` from these three lines and put in the same address:

   ```nginx
   set_real_ip_from 192.0.2.5;
   real_ip_header X-Forwarded-For;
   real_ip_recursive on;
   ```

3. Apply both:

   ```sh
   sudo nginx -t
   sudo systemctl reload php8.5-fpm nginx
   ```

**Only list proxies you run.** Anyone on the list can claim to be any visitor.

## 3. Check it

Log in through `https://music.example.com` and open **Settings > Audit**. The **Address** beside your login should be your own address, not the proxy's.

If Lossless and Found notices a proxy it hasn't been told about, the **Users** page says so and shows the address to add.

It is also wise to let only the proxy reach Lossless and Found's port 80, for example with the server's firewall.
