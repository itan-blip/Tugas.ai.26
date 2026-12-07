# WorkPlan Pro Workshop — Sistem Penjadwalan & Workplan Terstruktur

PHP 8.1+ (PDO) + MySQL 8 / MariaDB. Tanpa framework, siap jalan di Laragon.

## Instalasi (Laragon)
1. Salin folder proyek ke `C:\laragon\www\workplan` (nama folder bebas).
2. Jalankan Laragon (Apache + MySQL), lalu impor `database/database.sql`
   (HeidiSQL / phpMyAdmin, atau: `mysql -u root < database/database.sql`).
3. Bila user/password MySQL berbeda, ubah `config/database.php`.
4. Buka `http://localhost/workplan/login.php`.

Akun demo: `admin@workshop.id` / `admin123` (atau tombol "Masuk Cepat").

## Fitur
| Ide | Implementasi |
|---|---|
| Sistem Penjadwalan & Workplan | `jadwal_customer.php` (input booking + skor prioritas), `workplan.php` (susun otomatis/manual, progres) |
| Asisten Checker Kapasitas | `kapasitas.php`, `api_cek_kapasitas.php` (slot tersedia & deteksi bentrok teknisi/bay/shift) |
| Asisten Reminder | Panel di `index.php`: tenggat kritis < 3 jam, kendala material, stok di bawah minimum |

## Alur kerja
1. Input booking → skor prioritas dihitung (prioritas + kedekatan tenggat − penalti material).
2. "Susun Workplan Otomatis" → booking diurutkan skor, dicarikan teknisi (sesuai spesialisasi) + bay (sesuai tipe) tanpa bentrok.
3. Booking dengan material "Menunggu Part" tertahan sampai stok siap.
4. Teknisi/manajer memperbarui progres; saat Selesai, stok part dipotong otomatis.
