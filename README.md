# Rekap Pengumpulan Tugas Google Drive (Python + PHP + GitHub + Vercel)

Sistem ini memantau folder Google Drive **`PENGUMPULAN SELURUH TUGAS`** (`1UpE5wK7oqFoUahACyeK4oy0WTMeCa-p8`) secara berkala menggunakan **Python**, menyimpan hasilnya ke `data/rekap.json` dan `data/rekap.xlsx`, lalu menampilkannya dalam dashboard web **PHP** yang di-hosting di **Vercel** melalui **GitHub**.

## Struktur Proyek

- `checker/check_drive.py` — Skrip Python untuk mengecek 12 folder kelompok & 16 subfolder tugas mingguan di Google Drive, menghasilkan `data/rekap.json` dan `data/rekap.xlsx`.
- `api/index.php` — Halaman web dashboard PHP (tabel matriks kelompok × Minggu 1–16, filter status, detail file per tugas, dan tombol download Excel).
- `api/export_excel.php` — Endpoint PHP untuk mengunduh file `.xlsx` (mendukung filter `?status=Lengkap|Sebagian|Belum`).
- `api/rekap.php` — Endpoint JSON API untuk membaca data `data/rekap.json`.
- `.github/workflows/sync-drive.yml` — GitHub Actions yang menjalankan `check_drive.py` otomatis setiap 30 menit dan me-push hasilnya (sehingga Vercel otomatis ter-update).
- `vercel.json` — Konfigurasi runtime `vercel-php`.

---

## 1. Persiapan Kredensial Google Drive API

Agar skrip Python dapat membaca isi folder Drive secara otomatis di server (tanpa login browser):

- **Opsi A (Paling Mudah — jika folder Drive diset *Anyone with the link / Viewer*):**
  1. Buka [Google Cloud Console](https://console.cloud.google.com/).
  2. Aktifkan **Google Drive API**.
  3. Buat **API Key** di menu *APIs & Services > Credentials*.
  4. Simpan nilainya sebagai `GOOGLE_API_KEY`.

- **Opsi B (Folder Privat — menggunakan Service Account):**
  1. Di Google Cloud Console, aktifkan **Google Drive API**.
  2. Buat **Service Account** lalu buat key format **JSON**.
  3. **Share** folder Google Drive `PENGUMPULAN SELURUH TUGAS` ke email Service Account tersebut (hak akses *Viewer*).
  4. Simpan file JSON sebagai `service_account.json` (untuk lokal) atau salin seluruh isi JSON-nya ke secret `GOOGLE_SERVICE_ACCOUNT_JSON` di GitHub.

---

## 2. Menjalankan di Lokal

```bash
# 1. Install library Python
pip install -r requirements.txt

# 2. Salin .env.example menjadi .env lalu isi GOOGLE_API_KEY atau letakkan service_account.json
cp .env.example .env

# 3. Jalankan pengecekan sekali (atau gunakan --demo untuk data contoh)
python checker/check_drive.py

# Atau jalankan pengecekan berkala setiap 30 menit di lokal:
python checker/check_drive.py --watch --interval 30

# 4. Jalankan server PHP lokal untuk melihat website
php -S localhost:8000 -t .
```

Lalu buka `http://localhost:8000/api/index.php`.

---

## 3. Hosting di GitHub & Vercel (1 Link Website + Update Berkala)

1. **Push proyek ini ke GitHub** (pastikan `.env` dan `service_account.json` tidak ikut ter-push karena sudah ada di `.gitignore`).
2. **Atur GitHub Secrets** di repo GitHub (*Settings > Secrets and variables > Actions*):
   - Tambahkan `GOOGLE_API_KEY` **atau** `GOOGLE_SERVICE_ACCOUNT_JSON`.
   - Opsional: `DRIVE_FOLDER_ID` (default sudah `1UpE5wK7oqFoUahACyeK4oy0WTMeCa-p8`).
   - Pastikan di *Settings > Actions > General > Workflow permissions* terpilih **Read and write permissions**.
3. **Deploy ke Vercel**:
   - Buka [Vercel](https://vercel.com), klik **Add New Project**, pilih repository GitHub Anda, lalu klik **Deploy**.
   - Vercel akan langsung membaca `vercel.json` dan menyajikan website PHP Anda di 1 link publik (`https://nama-project.vercel.app`).
   - Setiap kali GitHub Actions selesai mengecek Drive (tiap 30 menit atau saat dijalankan manual di tab *Actions*), data terbaru otomatis ter-commit dan Vercel otomatis memperbarui website Anda.
