# Panduan Pemakaian Image OpenSID (GHCR)

> Disusun berdasarkan kasus migrasi nyata dari image lama (`alpine-apache2-php81`,
> berjalan sebagai user `apache`/uid 100, dua port 80+443) ke
> `ghcr.io/sutriadi/opensid` (berjalan sebagai `www-data`/uid 82, satu port 8080
> HTTP saja), termasuk semua kendala yang benar-benar ditemui saat migrasi dan
> cara mengatasinya.

## Ikhtisar

- Kode OpenSID sudah ada **di dalam image** (read-only, dimiliki root). Tidak
  perlu lagi mount seluruh `htdocs/` — hanya 3 folder **data** yang perlu
  disimpan di luar container.
- Proses berjalan sebagai **`www-data` (uid/gid 82)**, bukan `apache` (uid 100)
  seperti image lama. Folder data yang di-*bind mount* dari host harus dimiliki
  uid 82, atau container akan gagal start (lihat bagian Troubleshooting).
- Image **hanya melayani HTTP di satu port, 8080** — tidak ada HTTPS langsung.
  Kalau situs diakses lewat HTTPS, TLS **wajib** ditangani reverse proxy
  (nginx/Caddy/Traefik/Cloudflare Tunnel) di depannya.
- Root filesystem **read-only**, `cap_drop: ALL`, `no-new-privileges`. Pemindai
  forensik bawaan (`opensid-scan`) sudah terpasang di dalam image.
- Mendukung **Docker maupun Podman** (perbedaan kecilnya dicatat di bagian
  khusus podman di bawah).

## Mulai cepat (instalasi baru)

```yaml
services:
  desa_contoh:
    image: ghcr.io/sutriadi/opensid:ci-docker-image
    container_name: desa_contoh
    restart: unless-stopped

    environment:
      OPENSID_DB_HOST: "host-database-anda"
      OPENSID_DB_NAME: "nama_db"
      OPENSID_DB_USER: "user_db"
      OPENSID_DB_PASSWORD: "password_db"
      OPENSID_TRUSTED_HOSTS: "contoh.desa.id"
      # Kosongkan agar dibuat acak & dicetak sekali di log; atau isi sendiri:
      OPENSID_ADMIN_PASSWORD: ""
      # Opsional, demi keamanan (lihat bagian "Keamanan akun admin"):
      OPENSID_ADMIN_USERNAME: ""

    ports:
      - "127.0.0.1:8080:8080"

    read_only: true
    cap_drop: [ALL]
    security_opt: ["no-new-privileges:true"]
    pids_limit: 256
    tmpfs:
      - /tmp:size=256m,mode=1777
      - /var/www/html/storage/framework:size=128m,mode=1777

    volumes:
      - /home/desa_contoh/volume/opensid/desa:/var/www/html/desa:z
      - /home/desa_contoh/volume/opensid/backup_inkremental:/var/www/html/backup_inkremental:z
      - /home/desa_contoh/volume/opensid/storage-logs:/var/www/html/storage/logs:z
```

Database dan user-nya harus sudah dibuat lebih dulu (kosong, tanpa skema) —
OpenSID menjalankan migrasinya sendiri saat pertama diakses lewat browser.

## Variabel lingkungan

Setiap variabel `OPENSID_*` juga bisa diberikan sebagai `OPENSID_*_FILE` (path
berkas, mis. Docker/Kubernetes secret); nilai dari `_FILE` didahulukan.

| Variabel | Bawaan | Keterangan |
|---|---|---|
| `OPENSID_DB_HOST` | – | Host database. Kosong = pakai `desa/config/database.php` yang sudah ada apa adanya. |
| `OPENSID_DB_PORT` / `_NAME` / `_USER` | `3306` / `opensid` / `opensid` | |
| `OPENSID_DB_PASSWORD` | kosong | Maks. 80 karakter (batas OpenSID). |
| `OPENSID_DB_WAIT` | `60` | Detik menunggu database siap sebelum lanjut. |
| `OPENSID_ADMIN_PASSWORD` | acak | Password admin awal; hanya dipakai bila password admin masih `sid304`. 8–20 karakter, ada angka, huruf kecil, huruf besar, simbol, tanpa spasi. |
| `OPENSID_ADMIN_USERNAME` | `admin` | Username admin awal (opsional, demi keamanan — lihat bagian tersendiri di bawah). 3–100 karakter, huruf/angka/`._-`, tidak boleh `admin`. |
| `OPENSID_TRUSTED_HOSTS` | kosong | Daftar domain (pisah koma) yang diizinkan di header `Host`. Sangat dianjurkan di produksi. |
| `OPENSID_COOKIE_SECURE` | `auto` | `auto` = cookie `Secure` bila permintaan lewat HTTPS (dari `X-Forwarded-Proto`); `true`/`false` untuk memaksa. |
| `OPENSID_ENCRYPTION_KEY` | acak | Kunci tanda-tangan tautan verifikasi; dibuat acak dan dipertahankan di `desa/config/config.php`. |
| `CI_ENV` | `production` | `production` \| `testing` \| `development` (jangan `development` di produksi). |

## Sebelum pertama kali dijalankan

Kalau memakai *bind mount* (folder host, bukan named volume), folder itu harus
sudah dimiliki uid/gid **82** sebelum container pertama kali start:

```bash
mkdir -p /home/desa_contoh/volume/opensid/{desa,backup_inkremental,storage-logs}
chown -R 82:82 /home/desa_contoh/volume/opensid
```

Kalau host memakai SELinux (terlihat dari flag `:z` di volume compose), setelah
`chown` pastikan juga konteksnya benar:

```bash
ls -laZ /home/desa_contoh/volume/opensid/desa
# bila bukan tipe yang bisa diakses container (biasanya container_file_t):
restorecon -R /home/desa_contoh/volume/opensid/
```

Named volume (`volumes: {desa: {}}` tanpa path host) tidak perlu langkah ini —
otomatis dimiliki uid yang benar.

## Catatan khusus Podman

- **`tmpfs` tidak menerima opsi mount `uid=`/`gid=`** seperti di Docker —
  memakainya akan gagal dengan `Error: unknown mount option "uid=82": invalid
  mount option`. Gunakan `mode=1777` saja (writable oleh semua di dalam
  namespace container, tetap aman karena tidak terlihat dari luar container).
- Podman CLI drop-in compatible dengan Docker; `podman compose` dan `podman
  exec` dipakai persis seperti contoh `docker compose`/`docker exec` di
  seluruh panduan ini.

## Reverse proxy TLS (nginx)

Karena image hanya melayani HTTP di port 8080, konfigurasi nginx yang
sebelumnya mengarah ke port HTTPS image lama (mis. `55334`) harus diubah ke
port HTTP compose yang baru, dan tambahkan `X-Forwarded-Proto https` agar
OpenSID tahu koneksi aslinya HTTPS (dipakai untuk menandai cookie sesi sebagai
`Secure`):

```nginx
upstream contoh_backend {
  server 127.0.0.1:8080;   # port compose, HTTP -- BUKAN port HTTPS image lama
}

server {
  server_name contoh.desa.id;

  location / {
    proxy_pass http://contoh_backend/;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto https;
    proxy_buffering off;
  }

  listen 443 ssl; # managed by Certbot
  ssl_certificate /etc/letsencrypt/live/contoh.desa.id/fullchain.pem;
  ssl_certificate_key /etc/letsencrypt/live/contoh.desa.id/privkey.pem;
}
```

Gejala kalau ini terlewat: **502 Bad Gateway** — nginx mencoba menghubungi
port/skema yang sudah tidak ada yang mendengarkan di image baru.

## Keamanan akun admin

Dua kredensial bawaan OpenSID terkenal publik dan sama di semua instalasi:
username `admin` dan password `sid304`. Image ini otomatis mengganti
**password** pada first-run (dibuat acak dan dicetak **sekali** di log, atau
ditentukan sendiri lewat `OPENSID_ADMIN_PASSWORD`). Demi keamanan tambahan,
**username**-nya juga bisa diganti sekaligus lewat `OPENSID_ADMIN_USERNAME`,
hanya pada instalasi baru (berlaku sekali, selama password masih bawaan
`sid304`; tidak pernah menimpa username yang sudah diubah sendiri lewat
aplikasi).

Melihat password awal di log:

```bash
podman compose logs web | grep -A4 "Akun admin awal"
# atau: docker compose logs web | grep -A4 "Akun admin awal"
```

## Pemindai forensik bawaan (`opensid-scan`)

Terpasang di `/usr/local/bin/opensid-scan` di dalam image, kapan saja:

```bash
podman exec -it desa_contoh opensid-scan
# atau: docker compose exec web opensid-scan
```

Memeriksa (semuanya baca-saja, tidak mengubah apa pun): file PHP/eksekusi di
folder data (upload, arsip, logo, dll.), tanda-tanda kode webshell, `.htaccess`
yang mengaktifkan eksekusi PHP, file *world-writable*, file yang baru diubah,
cron job, proses & koneksi jaringan yang berjalan, dan fungsi PHP berbahaya
yang masih aktif. Baris berawalan `!!` adalah temuan prioritas.

## Troubleshooting

| Gejala | Penyebab | Perbaikan |
|---|---|---|
| `Error: unknown mount option "uid=82": invalid mount option` saat `podman compose up` | Podman tidak menerima opsi tmpfs `uid=`/`gid=` | Hapus `uid=`/`gid=` dari baris `tmpfs`, pakai `mode=1777` saja |
| Log container banjir `[opensid] KESALAHAN: <folder> tidak bisa ditulis oleh uid 82` | Folder *bind mount* di host belum dimiliki uid 82 (masih root dari image lama, biasanya uid 100/`apache`) | `chown -R 82:82` ke ketiga folder data di host (dan `restorecon` bila SELinux aktif) |
| `502 Bad Gateway` dari nginx, padahal `podman ps` menunjukkan container `Up` | Konfigurasi reverse proxy masih mengarah ke port/skema HTTPS image lama yang sudah tidak ada | Ubah upstream nginx ke port HTTP compose yang baru + tambahkan `X-Forwarded-Proto https` (lihat bagian Reverse proxy di atas) |
| `curl http://127.0.0.1:<port>/` dari host pun gagal `Connection refused` | Container crash-loop (biasanya karena penyebab baris di atas — folder data tidak bisa ditulis) sehingga Apache tidak pernah sampai listen | Cek `podman logs --tail 50 <container>` untuk pesan `KESALAHAN` yang sebenarnya, perbaiki akar masalahnya, lalu restart |
| Tidak tahu password admin awal | Baris log "Akun admin awal" sudah lewat tertimbun log lain, atau belum pernah first-run berhasil | `podman compose logs web \| grep -A4 "Akun admin awal"`; atau set `OPENSID_ADMIN_PASSWORD` lalu restart (hanya berlaku bila password masih bawaan `sid304`) |

## Migrasi dari image lama

Ringkasan perubahan yang perlu disiapkan saat memindahkan instalasi lama
(mis. `alpine-apache2-php81`, user `apache`/uid 100, port 80+443) ke image ini:

1. **Volume** — ganti mount seluruh `htdocs/` dengan hanya 3 folder data:
   `desa/`, `backup_inkremental/`, `storage/logs/`.
2. **Kepemilikan** — `chown -R 82:82` ketiga folder itu di host (lihat
   "Sebelum pertama kali dijalankan").
3. **Port** — image baru hanya expose `8080` (HTTP). Port 80/443 lama tidak
   lagi dipakai container; TLS pindah sepenuhnya ke reverse proxy.
4. **Reverse proxy** (bila ada) — perbarui upstream-nya ke port compose yang
   baru dengan skema `http://` (lihat bagian Reverse proxy di atas).
5. **Kredensial database** — isi lewat `OPENSID_DB_*`; data `desa/` lama (bila
   dipindahkan, bukan instalasi baru) harus ikut dibawa bersama database-nya
   (termasuk `desa/app_key` — kalau tidak cocok dengan database, aplikasi
   menolak masuk).
6. Setelah container jalan, verifikasi lewat `opensid-scan` dan cek
   `podman logs` untuk memastikan tidak ada `KESALAHAN` yang tersisa.
