<?php

namespace Database\Seeders;

use App\Models\JenisUsaha;
use App\Models\KategoriProduk;
use App\Models\Produk;
use App\Models\Umkm;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Impor Kaggle "Indonesia E-Commerce Dataset: Tokopedia Listings"
 * (pandaa12/indonesia-e-commerce-dataset-tokopedia-listings).
 *
 * Unduh CSV-nya ke database/data/tokopedia_listings.csv (atau set TOKOPEDIA_CSV),
 * lalu: php artisan db:seed --class=TokopediaSeeder   (TOKOPEDIA_LIMIT=500 default)
 *
 * Idempotent per (toko, nama produk). Nama kolom dideteksi lewat alias di ALIAS
 * karena skema CSV belum diverifikasi — kolom tak dikenal di-skip, tambah alias bila perlu.
 */
class TokopediaSeeder extends Seeder
{
    private const HARGA_MIN = 1000;
    private const HARGA_MAX = 50000000;

    private const ALIAS = [
        'nama' => ['title', 'name', 'product_name', 'product', 'nama', 'nama_produk', 'nama produk'],
        'harga' => ['price', 'harga', 'price_idr', 'final_price', 'price_actual', 'harga (idr)'],
        'toko' => ['shop_name', 'shop', 'seller', 'seller_name', 'store', 'store_name', 'toko', 'nama toko'],
        'lokasi' => ['shop_location', 'location', 'city', 'seller_location', 'lokasi', 'lokasi toko'],
        'kategori' => ['category', 'kategori', 'category_name', 'main_category'],
        'terjual' => ['sold', 'sold_count', 'terjual', 'items_sold', 'count_sold', 'terjual'],
        'gambar' => ['image', 'image_url', 'img', 'thumbnail', 'gambar', 'image_link'],
        'deskripsi' => ['description', 'deskripsi', 'desc'],
    ];

    public function run(): void
    {
        $path = env('TOKOPEDIA_CSV', database_path('data/tokopedia_listings.csv'));
        if (! is_file($path)) {
            $this->command?->error("CSV tidak ditemukan: $path (unduh dari Kaggle dulu).");

            return;
        }
        $limit = (int) env('TOKOPEDIA_LIMIT', 500);

        $fh = fopen($path, 'r');
        $header = fgetcsv($fh);
        if ($header) {
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); // BOM
        }
        $col = $this->mapColumns(array_map(fn ($h) => strtolower(trim((string) $h)), $header ?: []));
        if (! isset($col['nama'], $col['harga'])) {
            $this->command?->error('Kolom nama/harga tak dikenali. Header: '.implode(', ', $header ?: []));

            return;
        }

        $jenisId = JenisUsaha::firstOrCreate(['nama_usaha' => 'Marketplace'])->id;
        $n = $dup = $skip = 0;

        DB::transaction(function () use ($fh, $col, $limit, $jenisId, &$n, &$dup, &$skip) {
            while ($n < $limit && ($row = fgetcsv($fh)) !== false) {
                $get = fn (string $k) => isset($col[$k]) ? trim((string) ($row[$col[$k]] ?? '')) : '';

                $nama = mb_substr($get('nama'), 0, 100);
                $harga = $this->angka($get('harga'));
                if ($nama === '' || $harga < self::HARGA_MIN || $harga > self::HARGA_MAX) {
                    $skip++; // harga tak wajar (data kotor Tokopedia) atau nama kosong
                    continue;
                }

                $namaToko = mb_substr($get('toko') ?: 'Toko Tokopedia', 0, 100);
                $umkm = Umkm::firstOrCreate(
                    ['nama_umkm' => $namaToko],
                    [
                        'alamat' => mb_substr($get('lokasi'), 0, 150) ?: null,
                        'deskripsi' => 'Toko contoh dari dataset Tokopedia Listings (Kaggle).',
                        'jenis_usaha_id' => $jenisId,
                        'status' => true,
                    ]
                );

                $kat = $get('kategori');
                $terjual = $this->terjual($get('terjual'));

                $p = Produk::firstOrCreate(
                    ['umkm_id' => $umkm->id, 'nama_produk' => $nama],
                    [
                        'kategori_produk_id' => $kat !== ''
                            ? KategoriProduk::firstOrCreate(['nama' => mb_substr($kat, 0, 100)])->id
                            : null,
                        'harga' => $harga,
                        'harga_modal' => (int) round($harga * 0.75), // dataset tak punya modal: asumsi 75%
                        'stok' => max(10, min(500, $terjual)),
                        'deskripsi' => $get('deskripsi') ?: $nama,
                        'gambar' => preg_match('#^https?://#', $get('gambar')) ? mb_substr($get('gambar'), 0, 150) : null,
                        'show' => true,
                    ]
                );
                $p->wasRecentlyCreated ? $n++ : $dup++;
            }
        });

        fclose($fh);
        $this->command?->info("Tokopedia: $n produk baru, $dup duplikat/sudah ada, $skip dilewati (harga di luar Rp".self::HARGA_MIN."–".self::HARGA_MAX." atau nama kosong).");
    }

    /** @return array<string,int> kunci kanonik => indeks kolom */
    private function mapColumns(array $header): array
    {
        $map = [];
        foreach (self::ALIAS as $key => $aliases) {
            foreach ($aliases as $a) {
                if (($i = array_search($a, $header, true)) !== false) {
                    $map[$key] = $i;
                    break;
                }
            }
        }

        return $map;
    }

    /** "Rp1.234.567" / "1234567.0" -> int. Titik ribuan vs desimal: ".dd" di akhir = desimal. */
    private function angka(string $s): int
    {
        $s = preg_replace('/\.\d{1,2}$/', '', preg_replace('/[^\d.]/', '', $s));

        return (int) str_replace('.', '', $s);
    }

    /** "1rb+ terjual" -> 1000, "2,5rb" -> 2500, "350" -> 350. */
    private function terjual(string $s): int
    {
        if (! preg_match('/([\d.,]+)\s*(rb|k|jt)?/i', $s, $m)) {
            return 0;
        }
        $v = (float) str_replace(',', '.', $m[1]);
        $mult = match (strtolower($m[2] ?? '')) {
            'rb', 'k' => 1000,
            'jt' => 1000000,
            default => 1,
        };

        return (int) round($v * $mult);
    }
}
