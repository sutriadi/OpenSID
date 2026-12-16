<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Penjaga CSRF untuk aksi pengubah data yang dipicu lewat permintaan GET.
 *
 * Latar belakang: perlindungan CSRF bawaan CodeIgniter hanya memeriksa POST. Banyak aksi di panel admin
 * (hapus, kunci/buka kunci, ubah status, dst.) dipanggil lewat tautan GET biasa, dan cookie sesi
 * SameSite=Lax tetap dikirim pada navigasi tingkat-atas lintas situs. Akibatnya halaman di situs lain
 * dapat memicu aksi tersebut atas nama admin yang sedang masuk (cukup dengan mengarahkan browser-nya).
 *
 * Penjaga ini tidak mengubah satu pun tautan/tampilan: permintaan GET ke metode yang namanya menandakan
 * perubahan data ditolak bila browser sendiri menyatakan permintaan itu berasal dari situs lain.
 *  - Browser modern mengirim Sec-Fetch-Site: hanya "same-origin" dan "none" (diketik/bookmark) yang lolos.
 *  - Browser lama tanpa header itu: bila ada Origin/Referer, host-nya harus sama dengan host permintaan.
 *  - Klien tanpa kedua petunjuk itu (curl, API bertoken, cron) tidak ditolak: serangan CSRF memerlukan
 *    browser korban, dan browser selalu mengirim salah satunya pada permintaan lintas situs.
 */
final class CsrfGetGuard
{
    /**
     * Awalan nama metode controller yang dianggap mengubah data.
     * Sengaja berupa daftar awalan, bukan "semua metode", agar halaman baca/tampilan tetap bisa dibuka dari tautan luar.
     */
    private const POLA_METODE_MUTASI = '/^(delete|hapus|lock|unlock|kunci|buka_kunci|user_lock|user_unlock|clear|kosongkan|kembalikan|ajax_kembalikan|reset|sterilkan|aktifkan|nonaktifkan|deactivate|proses|simpan|salin|batal|perbarui|mutakhirkan|bersihkan|acak|exec_backup|inkremental_delete|tindakan_ubah|pindah_kolektif|keluarkan|add_exist|ajax_add|markAsRead|markCategoryAsRead|default_server|ubah_status|status|edit_status|restore|trigger_|perbaiki|ttd|aksi|cache_|pindai)/i';

    /**
     * @param array<string, mixed> $server isi $_SERVER
     */
    public static function tolak(string $metodeHttp, string $namaMetodeController, array $server): bool
    {
        if (strtoupper($metodeHttp) !== 'GET') {
            return false; // POST dst. sudah dijaga token CSRF CodeIgniter.
        }

        if (! self::metodeMengubahData($namaMetodeController)) {
            return false;
        }

        $site = strtolower(trim((string) ($server['HTTP_SEC_FETCH_SITE'] ?? '')));
        if ($site !== '') {
            return ! in_array($site, ['same-origin', 'none'], true);
        }

        // Browser lama tanpa Fetch Metadata: bandingkan host Origin/Referer dengan host permintaan.
        $asal = (string) ($server['HTTP_ORIGIN'] ?? '');
        if ($asal === '' || $asal === 'null') {
            $asal = (string) ($server['HTTP_REFERER'] ?? '');
        }
        if ($asal === '') {
            return false;
        }

        $hostAsal      = self::hostSaja((string) parse_url($asal, PHP_URL_HOST));
        $hostPermintaan = self::hostSaja((string) ($server['HTTP_HOST'] ?? ''));

        return $hostAsal === '' || $hostPermintaan === '' || $hostAsal !== $hostPermintaan;
    }

    public static function metodeMengubahData(string $namaMetodeController): bool
    {
        return preg_match(self::POLA_METODE_MUTASI, $namaMetodeController) === 1;
    }

    private static function hostSaja(string $host): string
    {
        $host = strtolower(trim($host));
        // buang :port, tetapi biarkan literal IPv6 "[::1]" utuh
        if ($host !== '' && $host[0] !== '[' && str_contains($host, ':')) {
            $host = (string) strstr($host, ':', true);
        }

        return $host;
    }
}
