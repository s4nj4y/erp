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

    /** Tebakan kategori dari kata kunci nama (CSV tak punya kolom kategori): [nama, warna hex, regex]. Urutan = prioritas. */
    private const KATEGORI = [
        ['Makanan Hewan', 'a16207', 'dog food|cat food|raw ?food|makanan (kucing|anjing)|pasir kucing|kandang|aquarium|anjing|kucing|\bdogs?\b|\bcats?\b|barf'],
        ['Elektronik', '2563eb', 'bluetooth|wireless|speaker|laptop|mouse|keyboard|charger|kabel|earphone|headset|gaming|powerbank|monitor|\binch\b|\bhp\b|handphone|smartwatch|\bled\b|\bcctv\b|printer|\busb\b'],
        ['Otomotif', '475569', 'motor|mobil|helm|\bjok\b|spion|\boli\b|\bban\b|knalpot|\baki\b'],
        ['Kecantikan', 'db2777', 'serum|parfum|skincare|lipstik|lipstick|cream|krim|sabun|shampoo|sampo|bedak|masker|hair|rambut|facial|toner|sunscreen|lotion|body'],
        ['Tas & Dompet', '7c3aed', '\btas\b|ransel|backpack|dompet|koper|sling|totebag|tote bag|clutch|\bbag'],
        ['Sepatu & Sandal', '0d9488', 'sepatu|sandal|sneaker|selop|\bboots?\b'],
        ['Fashion', 'e11d48', 'manset|handsock|arm sleeve|kaos|baju|kemeja|celana|jaket|hijab|dress|\brok\b|gamis|sarung|batik|pakaian|hoodie|sweater|daster|kerudung|jilbab|kacamata|cincin|kalung|gelang|jam tangan|\btopi\b'],
        ['Anak & Mainan', 'f59e0b', 'mainan|boneka|\banak\b|bayi|baby|lego|puzzle|kids|\btoy'],
        ['Makanan & Minuman', 'ea580c', 'makan|snack|keripik|kopi|\bteh\b|susu|minyak|\bgram\b|sambal|bumbu|madu|coklat|cokelat|biskuit|\bmie\b|beras|\bgula\b|permen|\bkue\b|roti|sirup|minuman|\bjus\b'],
        ['Rumah Tangga', '16a34a', 'blender|chopper|juicer|mixer|meja|kursi|lemari|\brak\b|dinding|lampu|bantal|handuk|botol|lantai|pintu|kaca|cermin|kasur|sprei|gorden|karpet|panci|piring|gelas|kotak|stainless|plastik|kunci|gantungan|dapur|sapu|ember'],
        ['Buku & Alat Tulis', '0ea5e9', 'buku|pensil|pulpen|bolpoin|kertas|spidol|notebook'],
    ];
    private const LAINNYA = ['Lainnya', '6b7280'];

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

                [$kat, $warna] = $get('kategori') !== ''
                    ? [$get('kategori'), self::LAINNYA[1]]
                    : self::tebakKategori($nama);
                $terjual = $this->terjual($get('terjual'));

                $p = Produk::firstOrCreate(
                    ['umkm_id' => $umkm->id, 'nama_produk' => $nama],
                    [
                        'kategori_produk_id' => KategoriProduk::firstOrCreate(['nama' => mb_substr($kat, 0, 100)])->id,
                        'harga' => $harga,
                        'harga_modal' => (int) round($harga * 0.75), // dataset tak punya modal: asumsi 75%
                        'stok' => max(10, min(500, $terjual)),
                        'deskripsi' => $get('deskripsi') ?: $nama,
                        'gambar' => preg_match('#^https?://#', $get('gambar'))
                            ? mb_substr($get('gambar'), 0, 150)
                            : self::placeholder($kat, $warna),
                        'show' => true,
                    ]
                );
                $p->wasRecentlyCreated ? $n++ : $dup++;
            }
        });

        fclose($fh);
        $isi = $this->isiKategoriKosong();
        $this->command?->info("Tokopedia: $n produk baru, $dup duplikat/sudah ada, $skip dilewati (harga di luar Rp".self::HARGA_MIN."–".self::HARGA_MAX." atau nama kosong), $isi diberi kategori+placeholder.");
    }

    /** Backfill: produk toko Marketplace yang masih tanpa kategori (impor lama) diberi kategori tebakan + placeholder. Jalankan dengan TOKOPEDIA_LIMIT=0 untuk hanya backfill. */
    private function isiKategoriKosong(): int
    {
        $jenisId = JenisUsaha::where('nama_usaha', 'Marketplace')->value('id');
        $n = 0;
        $lainnyaId = KategoriProduk::where('nama', self::LAINNYA[0])->value('id');
        Produk::withoutGlobalScopes()
            ->whereIn('umkm_id', Umkm::where('jenis_usaha_id', $jenisId)->select('id'))
            ->where(fn ($q) => $q->whereNull('kategori_produk_id')->orWhere('kategori_produk_id', $lainnyaId))
            ->each(function (Produk $p) use (&$n) {
                [$kat, $warna] = self::tebakKategori($p->nama_produk);
                $p->update([
                    'kategori_produk_id' => KategoriProduk::firstOrCreate(['nama' => $kat])->id,
                    // placeholder lama (placehold.co) ikut diganti; gambar asli dari CSV tak disentuh
                    'gambar' => (! $p->gambar || str_contains($p->gambar, 'placehold.co')) ? self::placeholder($kat, $warna) : $p->gambar,
                ]);
                $n++;
            });

        return $n;
    }

    /** @return array{0:string,1:string} [nama kategori, warna hex] */
    public static function tebakKategori(string $nama): array
    {
        $n = mb_strtolower($nama).' ';
        foreach (self::KATEGORI as [$kat, $warna, $re]) {
            if (preg_match("/$re/u", $n)) {
                return [$kat, $warna];
            }
        }

        return self::LAINNYA;
    }

    /** Placeholder per kategori (URL eksternal placehold.co, seperti picsum di seeder demo lain). */
    public static function placeholder(string $kategori, string $warna): string
    {
        return "https://placehold.co/600x600/{$warna}/ffffff.png?text=".rawurlencode($kategori);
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
