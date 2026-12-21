<?php
/**
 * KONFIGURASI API ARUMI.
 *
 * Cara pakai: salin file ini menjadi `config.php` (di folder yang sama),
 * lalu isi nilai di bawah. JANGAN kirim file config.php ke siapa pun.
 */
return [
    // --- Database (dari cPanel > MySQL Databases) ---
    'db_host' => 'localhost',
    'db_name' => 'arub1439_arumi',
    'db_user' => 'arub1439_app',
    'db_pass' => 'ISI_PASSWORD_DATABASE',

    // --- Kunci rahasia untuk menandatangani token login ---
    // Isi dengan teks acak PANJANG (minimal 32 karakter). Contoh cara
    // membuatnya ada di TUTORIAL_HOSTING.md. Kalau diganti, semua user
    // harus login ulang.
    'secret' => 'GANTI_DENGAN_TEKS_ACAK_MINIMAL_32_KARAKTER',

    // Lama login berlaku (hari).
    'token_days' => 7,

    // Zona waktu untuk NOW() / riwayat aktivitas (WIB = +07:00).
    'timezone' => '+07:00',

    // true = API menolak koneksi tanpa HTTPS (sangat disarankan).
    'require_https' => true,

    // true = pesan error database ditampilkan lengkap (hanya untuk uji
    // coba; set false saat dipakai sungguhan).
    'debug' => false,
];
