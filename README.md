# EKG Monitoring AF / Non-AF

Aplikasi web monitoring EKG berbasis Laravel untuk manajemen pasien, sesi rekaman EKG, grafik sinyal EKG, monitoring alat, dan persiapan klasifikasi AF / Non-AF.

Project ini sudah memakai schema Laravel baru, bukan lagi struktur Flask lama. Data contoh EKG berasal dari CSV alat lama dan sudah tersedia dalam seeder.

## Fitur Saat Ini

- Login admin berbasis session Laravel.
- Role `super_admin` dan `admin_puskesmas`.
- Dashboard status sistem, breakdown fasilitas kesehatan, dan sesi rekaman terbaru.
- Manajemen fasilitas kesehatan beserta kontak, alamat, alat, dan riwayat sesi.
- Penugasan banyak alat ke banyak fasilitas kesehatan.
- Manajemen pasien.
- Riwayat sesi rekaman EKG.
- Detail sesi rekaman dengan grafik:
  - Raw signal
  - Filtered signal
  - R-peaks
  - BPM
  - RR interval
- Monitoring service dan alat EKG.
- Seeder data CSV EKG:
  - `Anarianti`
  - `Wahyu Saputra`
- Command import CSV manual.
- MQTT listener command untuk integrasi alat.

## Kebutuhan Sistem

- PHP `8.2` atau lebih baru.
- Composer.
- MySQL atau MariaDB.
- Node.js dan npm, jika ingin build asset Vite.
- Ekstensi PHP umum Laravel:
  - `pdo_mysql`
  - `openssl`
  - `mbstring`
  - `tokenizer`
  - `xml`
  - `ctype`
  - `json`
  - `fileinfo`

Catatan test: beberapa test memakai SQLite. Jika `pdo_sqlite` tidak tersedia, test tertentu akan otomatis `skipped`.

## Struktur Penting

```text
app/
  Console/Commands/
    ImportLegacyEcgCsvCommand.php
    MqttListenCommand.php
  Http/Controllers/
  Models/

database/
  migrations/
  seeders/
    DatabaseSeeder.php
    LegacyEcgCsvSeeder.php
    data/
      anarianti_1_rs.csv
      3w.csv

resources/views/
  dashboard/
  patients/
  recordings/
  monitoring/
  devices/
  facilities/
  users/
  layouts/

routes/
  web.php
```

## Setup Dari Nol

1. Clone atau pindahkan folder project ke server/lokal.

2. Masuk ke folder project:

```bash
cd Ekg-project
```

3. Install dependency PHP:

```bash
composer install
```

4. Salin file environment:

```bash
cp .env.example .env
```

Di Windows PowerShell:

```powershell
Copy-Item .env.example .env
```

5. Generate application key:

```bash
php artisan key:generate
```

6. Buat database MySQL lokal.

Contoh nama database:

```sql
CREATE DATABASE ekg_af_local;
```

7. Sesuaikan `.env`:

```env
APP_NAME="EKG Monitoring"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=ekg_af_local
DB_USERNAME=root
DB_PASSWORD=
```

8. Jalankan migration dan seeder:

```bash
php artisan migrate:fresh --seed
```

Perintah ini akan:

- Membuat tabel Laravel.
- Membuat tabel domain EKG.
- Membuat 3 fasilitas kesehatan.
- Membuat user login.
- Membuat device EKG.
- Import CSV EKG dari:
  - `database/seeders/data/anarianti_1_rs.csv`
  - `database/seeders/data/3w.csv`

9. Jalankan server:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Dengan `APP_ENV=local` dan `QUEUE_CONNECTION=database`, perintah ini menyalakan serta memulai ulang worker prediksi apabila worker berhenti. Jangan jalankan worker prediksi manual untuk antrean yang sama selama mode otomatis aktif. Biarkan terminal server terbuka. Jika mengubah konfigurasi model atau antrean, hentikan dan jalankan ulang server.

10. Buka aplikasi:

```text
http://127.0.0.1:8000
```

## Akun Login Default

Password semua akun default:

```text
password
```

Daftar akun:

```text
superadmin@ekg.local
admin1@ekg.local
admin2@ekg.local
admin3@ekg.local
```

Role:

- `superadmin@ekg.local`: akses semua fasilitas kesehatan.
- `admin1@ekg.local`: akses Fasilitas Kesehatan 1.
- `admin2@ekg.local`: akses Fasilitas Kesehatan 2.
- `admin3@ekg.local`: akses Fasilitas Kesehatan 3.

## Data Seeder EKG

Seeder EKG berada di:

```text
database/seeders/LegacyEcgCsvSeeder.php
```

File CSV berada di:

```text
database/seeders/data/anarianti_1_rs.csv
database/seeders/data/3w.csv
```

Data pasien hasil seed:

```text
Anarianti | 43 | Perempuan
Wahyu Saputra | 51 | Laki-laki
```

Seeder akan menyimpan:

- Data pasien.
- Sesi rekaman.
- Raw signal.
- Filtered signal.
- R-peaks.
- BPM.
- RR interval.
- SDNN sederhana dari RR interval.
- Prediction sementara `PENDING_MODEL`.

## Import CSV Manual

Selain lewat seeder, data CSV bisa diimport manual:

```bash
php artisan ekg:import-legacy-csv database/seeders/data/anarianti_1_rs.csv database/seeders/data/3w.csv --replace --sample-rate=360
```

Opsi penting:

```text
--replace
```

Menghapus data pasien dan sesi EKG lokal sebelum import ulang. User, fasilitas kesehatan, dan device tetap dipertahankan.

## Menjalankan Seeder Saja

Jika database sudah ada dan hanya ingin isi ulang data:

```bash
php artisan db:seed --force
```

Jika hanya ingin menjalankan seeder CSV EKG:

```bash
php artisan db:seed --class=LegacyEcgCsvSeeder --force
```

## MQTT

Konfigurasi MQTT berada di `.env`:

```env
MQTT_HOST=160.187.144.147
MQTT_PORT=1883
MQTT_CLIENT_ID=ekg-laravel-subscriber
MQTT_DEVICE_UID=
MQTT_FASKES_ID=
MQTT_FASKES_CODE=
MQTT_AUTO_CREATE_PATIENT=true
MQTT_KEEPALIVE=60
MQTT_CONNECT_TIMEOUT=10
MQTT_RECONNECT_ATTEMPTS=0
MQTT_RECONNECT_DELAY=3
```

Menjalankan listener MQTT:

```bash
php artisan mqtt:listen
```

Topic baru yang direkomendasikan untuk beberapa alat yang aktif bersamaan:

```text
ekg/{device_uid}/faskes_code
ekg/{device_uid}/subjek
ekg/{device_uid}/tspt
ekg/{device_uid}/bpm
ekg/{device_uid}/RR
ekg/{device_uid}/rrlokal
ekg/{device_uid}/hrr
ekg/{device_uid}/rawdata
```

Contoh identitas sesi:

```text
ekg/EKG-DEVICE-1/faskes_code = PKM-001
ekg/EKG-DEVICE-1/subjek = PASIEN-001
```

`session_uuid` dibuat otomatis oleh server setelah paket rekaman lengkap. `device_uid` harus terdaftar dan mempunyai assignment aktif pada fasilitas kesehatan yang dikirim.

Topic lama tetap diterima untuk masa transisi:

```text
building/device_uid
building/faskes_id
building/faskes_code
building/subjek
building/tspt
building/bpm
building/RR
building/rrlokal
building/hrr
building/rawdata
```

Jika firmware lama belum mengirim identifier, isi `MQTT_DEVICE_UID` dan salah satu dari `MQTT_FASKES_ID` atau `MQTT_FASKES_CODE` di `.env`. Topic global `building/*` tidak aman untuk pengiriman beberapa alat secara bersamaan; gunakan format `ekg/{device_uid}/*` untuk mode multi-alat.

## Model Deep Learning EKG

Konfigurasi model berada di `.env`:

```env
EKG_PYTHON_BIN=auto
DL_MODEL_ENABLED=true
DL_USE_CUSTOM_PATHS=false
DL_PREDICTION_TIMEOUT=180
EKG_SAMPLE_RATE=250
EKG_MINIMUM_SAMPLES=1000
```

Model menggunakan sinyal mentah EKG dan menyimpan hasil `NON_AF`, `PERSISTENT_AF`, atau `PAROXYSMAL_AF`. Ketiga kelas ditampilkan terpisah. Hasil lama `AF` tetap disimpan dan ditampilkan sebagai **AF historis**. Versi prediksi baru mencatat nama folder model dan 12 karakter awal SHA-256 bobot, karena nama file bobot lama dan baru sama.

Dependency Python:

```bash
python -m pip install -r models/DeployFixAllDataEks3/requirements.txt
```

Rekomendasi environment model:

- Python 3.10, 3.11, atau 3.12.
- Gunakan dependensi dari `requirements.txt` paket model (`torch`, `numpy`, `pandas`, `scipy`, dan `neurokit2`) di interpreter yang sama dengan `EKG_PYTHON_BIN`.
- Pipeline, arsitektur, dan bobot dibaca langsung dari `models/DeployFixAllDataEks3`, relatif terhadap root Laravel. Path model lama dalam `.env` tidak dipakai, kecuali Anda mengaktifkan `DL_USE_CUSTOM_PATHS=true` untuk memakai `DL_MODEL_DIR`, `DL_PREDICT_SCRIPT`, atau `DL_MODEL_WEIGHTS` khusus.
- Jika tidak ada interpreter eksplisit yang valid, Laravel mencari Python di `.venv`, lalu di `PATH`. Di komputer baru, buat environment dari root proyek dengan `py -3.12 -m venv .venv` (Windows) atau `python3 -m venv .venv` (Linux). Instal dependensi memakai interpreter itu: `& .\.venv\Scripts\python.exe -m pip install -r models/DeployFixAllDataEks3/requirements.txt` di PowerShell, atau `.venv/bin/python -m pip install -r models/DeployFixAllDataEks3/requirements.txt` di Linux. Interpreter dan dependensinya tidak disimpan di repo.
- Untuk worker otomatis `artisan serve`, atur override di `.env`, bukan sebagai variabel sementara terminal. Setelah pull atau mengubah konfigurasi, jalankan `php artisan config:clear` dan mulai ulang server beserta worker.
- Untuk CSV dengan laju sampling terkalibrasi, isi nilai Hz pada formulir. Jika kosong, worker menyimpan laju hasil estimasi pipeline untuk grafik EKG, BPM, dan RR. Untuk membangun grafik rekaman lama tanpa mengubah label prediksinya, jalankan `php artisan ekg:rebuild-estimated-charts <id-sesi>`. Untuk MQTT, nilai eksplisit berasal dari `EKG_SAMPLE_RATE`; sesuaikan dengan alat.
- Untuk CSV multikolom, gunakan satu header sinyal yang jelas seperti `ECG` atau `Voltage`, atau isi **Nomor Kolom EKG** (mulai dari 1). Baris yang memiliki nilai sinyal kosong atau tidak valid ditolak agar posisi sampel tidak bergeser.

Jika model atau dependency belum tersedia, aplikasi akan menampilkan prediksi sebagai:

```text
PENDING_MODEL
```

Periksa kesiapan model setelah mengubah `.env` atau melakukan deployment:

```bash
php artisan config:cache
php artisan ekg:model-check --run
```

Setelah environment model sehat, proses ulang data pending yang sudah memiliki minimal 1.000 sampel tanpa upload ulang:

```bash
php artisan ekg:retry-pending --dry-run
php artisan ekg:retry-pending --limit=100
```

Rekaman di bawah 1.000 sampel tetap disimpan, tetapi tidak divisualisasikan, diprediksi, atau diproses oleh command retry. Model juga memerlukan minimal satu segmen 1.000 sampel setelah resampling ke 200 Hz (5 detik). Contohnya, pada laju input 360 Hz, 5 detik setara dengan 1.800 sampel mentah. Perbarui `EKG_MINIMUM_SAMPLES` jika masih disetel ke nilai lama, lalu restart worker dan listener MQTT.

Upload dari website mengirim prediksi ke queue terpisah agar proses PyTorch tidak dijalankan di dalam request web. Untuk pengembangan lokal, cukup jalankan `php artisan serve` setelah database dimigrasi dan model Python dikonfigurasi. Jika ingin mengelola worker secara manual, jalankan server dengan `php artisan serve --no-prediction-worker` dan jalankan worker berikut di terminal terpisah:

```bash
php artisan queue:work database --queue=ekg-predictions --sleep=1 --tries=1 --timeout=300
```

Gunakan Supervisor atau systemd di VPS agar worker otomatis hidup kembali setelah server restart. Konfigurasi queue yang diperlukan:

```env
QUEUE_CONNECTION=database
EKG_PREDICTION_QUEUE=ekg-predictions
DB_QUEUE_RETRY_AFTER=300
```

## Grafik EKG

Grafik EKG saat ini dibuat menyerupai ECG viewer lama:

- Raw signal: abu-abu.
- Filtered signal: biru.
- R-peaks: marker segitiga merah.
- Axis X: waktu dalam detik.
- Axis Y: amplitude.
- Mendukung horizontal scroll untuk sinyal panjang.

Grafik digunakan di:

- Monitoring.
- Detail pasien.
- Detail sesi rekaman.

## Command Umum

Membersihkan cache:

```bash
php artisan optimize:clear
```

Cache view:

```bash
php artisan view:cache
```

Menjalankan test:

```bash
php artisan test
```

Build asset frontend:

```bash
npm install
npm run build
```

Untuk development Vite:

```bash
npm run dev
```

## Setup Cepat Untuk Pindah Komputer

Urutan paling praktis:

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh --seed
php artisan serve --host=127.0.0.1 --port=8000
```

Di Windows PowerShell:

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
php artisan migrate:fresh --seed
php artisan serve --host=127.0.0.1 --port=8000
```

Pastikan database di `.env` sudah dibuat terlebih dahulu.

## Catatan Penting

- Database VPS tidak perlu disentuh untuk development lokal.
- Data CSV contoh sudah ikut repo, sehingga seeder bisa jalan di tempat baru.
- Jangan jalankan `migrate:fresh --seed` di VPS produksi tanpa backup, karena command tersebut menghapus ulang tabel.
- Untuk produksi, gunakan migration biasa:

```bash
php artisan migrate --force
```

Lalu seed hanya jika memang diperlukan:

```bash
php artisan db:seed --force
```

## Sync Database Legacy iot

Jika alat lama masih menulis langsung ke database legacy `iot`, aplikasi Laravel tidak perlu mengubah konfigurasi alat. Gunakan command sync untuk menyalin data legacy ke schema Laravel baru.

Tambahkan konfigurasi legacy database di `.env`:

```env
LEGACY_DB_CONNECTION=mysql
LEGACY_DB_HOST=127.0.0.1
LEGACY_DB_PORT=3306
LEGACY_DB_DATABASE=iot
LEGACY_DB_USERNAME=ekg_user
LEGACY_DB_PASSWORD=your_password
```

Jalankan migration baru:

```bash
php artisan migrate --force
```

Cek data tanpa insert:

```bash
php artisan ekg:sync-legacy-iot --dry-run --limit=10
```

Import terbatas:

```bash
php artisan ekg:sync-legacy-iot --limit=10
```

Import semua data baru dari `ecg_data` dan `recordekg`:

```bash
php artisan ekg:sync-legacy-iot --source=all --limit=500
```

Mode worker untuk server:

```bash
php artisan ekg:sync-legacy-iot --loop --sleep=5 --limit=100
```

Command ini hanya membaca database `iot`. Data yang sudah pernah masuk ditandai di tabel `legacy_imports`, sehingga command aman dijalankan berulang tanpa membuat duplikasi berdasarkan `source_table` dan `source_id`.
