<?php

namespace App\Services;

use App\Models\Kriteria;
use App\Models\PenilaianKandidat;
use App\Models\HasilSAW;
use App\Models\HasilTOPSIS;
use App\Models\Pelamar;
use App\Models\PelamarTahapan;
use App\Models\Lowongan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Class SpkCalculationService
 *
 * Service untuk melakukan perhitungan Sistem Pendukung Keputusan (SPK)
 * Mengimplementasikan dua metode: SAW (Simple Additive Weighting) dan TOPSIS
 */
class SpkCalculationService
{
    /**
     *Kumpulan kriteria aktif
     */
    protected $kriterias;

    /**
     *Matriks nilai mentah dari setiap alternatif
     */
    protected $matrixNilai;

    /**
     * Matriks hasil normalisasi
     */
    protected $matrixNormalisasi;

    /**
     * Matriks hasil pembobotan
     */
    protected $matrixTerbobot;

    /**
     * Konstruktor service
     * Mengambil semua kriteria yang aktif dan diurutkan berdasarkan ID
     */
    public function __construct()
    {
        $this->kriterias = Kriteria::where('is_active', true)->orderBy('id')->get();
    }

    /**
     * ============================================
     * METODE SAW (Simple Additive Weighting)
     * ============================================
     * Metode yang bekerja dengan menjumlahkan hasil perkalian
     * antara nilai kriteria yang telah dinormalisasi dengan bobot preferensi
     */

    /**
     * Melakukan perhitungan metode SAW untuk lowongan tertentu
     *
     * Langkah-langkah:
     * 1. Mengambil semua pelamar untuk lowongan tersebut
     * 2. Membangun matriks keputusan dari nilai setiap kriteria
     * 3. Menentukan nilai maksimum dan minimum setiap kriteria
     * 4. Melakukan normalisasi matriks (benefit: bagi max, cost: min bagi nilai)
     * 5. Menghitung nilai preferensi (total terbobot)
     * 6. Mengurutkan dan menyimpan hasil ranking
     */
    public function hitungSAW($lowonganId)
    {
        try {
            DB::beginTransaction();

            // 1. Ambil semua pelamar untuk lowongan ini
            $pelamars = Pelamar::whereHas('pelamarTahapan', function ($q) use ($lowonganId) {
                $q->where('lowongan_id', $lowonganId);
            })->get();

            // Validasi: apakah ada pelamar?
            if ($pelamars->isEmpty()) {
                return [
                    'success' => false,
                    'message' => 'Tidak ada kandidat untuk diproses'
                ];
            }

            // Ambil data lowongan untuk mengetahui slot yang tersedia
            $lowongan = Lowongan::find($lowonganId);
            $slot = $lowongan ? $lowongan->slot : 1;

            // Hitung total bobot untuk normalisasi bobot
            $totalBobot = $this->kriterias->sum('bobot');

            // 2. Bangun matriks keputusan
            $matrix = [];

            foreach ($pelamars as $pelamar) {
                foreach ($this->kriterias as $kriteria) {
                    $penilaian = PenilaianKandidat::where(
                        'pelamar_id',
                        $pelamar->id
                    )
                        ->where('lowongan_id', $lowonganId)
                        ->where('kriteria_id', $kriteria->id)
                        ->first();

                    $matrix[$pelamar->id][$kriteria->id] =
                        $penilaian
                        ? floatval($penilaian->nilai)
                        : 0;
                }
            }

            // 3. Tentukan nilai maksimum dan minimum setiap kriteria
            $maxValues = [];
            $minValues = [];

            foreach ($this->kriterias as $kriteria) {
                $nilaiKriteria = [];

                foreach ($pelamars as $pelamar) {
                    $nilaiKriteria[] = $matrix[$pelamar->id][$kriteria->id];
                }

                $maxValues[$kriteria->id] = max($nilaiKriteria);
                $minValues[$kriteria->id] = min($nilaiKriteria);
            }

            // 4-5. Normalisasi dan hitung nilai preferensi
            $hasilPerhitungan = [];

            foreach ($pelamars as $pelamar) {
                $nilaiTotal = 0;
                $detailPerhitungan = [];

                foreach ($this->kriterias as $kriteria) {
                    $nilai = $matrix[$pelamar->id][$kriteria->id];

                    // Normalisasi: benefit = nilai/max, cost = min/nilai
                    if ($kriteria->atribut == 'benefit') {
                        $normalisasi = $maxValues[$kriteria->id] > 0
                            ? $nilai / $maxValues[$kriteria->id]
                            : 0;
                    } else {
                        $normalisasi = $nilai > 0
                            ? $minValues[$kriteria->id] / $nilai
                            : 0;
                    }

                    // Normalisasi bobot dan hitung nilai terbobot
                    $bobotNormalisasi = $kriteria->bobot / $totalBobot;
                    $nilaiTerbobot = $normalisasi * $bobotNormalisasi;
                    $nilaiTotal += $nilaiTerbobot;

                    // Simpan detail untuk setiap kriteria
                    $detailPerhitungan[$kriteria->kode_kriteria] = [
                        'nama_kriteria' => $kriteria->nama_kriteria,
                        'atribut' => $kriteria->atribut,
                        'nilai_mentah' => $nilai,
                        'nilai_normalisasi' => round($normalisasi, 4),
                        'bobot' => $kriteria->bobot,
                        'bobot_normalisasi' => round($bobotNormalisasi, 4),
                        'nilai_terbobot' => round($nilaiTerbobot, 4),
                    ];
                }

                $hasilPerhitungan[] = [
                    'pelamar_id' => $pelamar->id,
                    'nilai_saw' => round($nilaiTotal, 4),
                    'detail' => $detailPerhitungan
                ];
            }

            // 6. Urutkan dari nilai tertinggi ke terendah
            usort($hasilPerhitungan, function ($a, $b) {
                return $b['nilai_saw'] <=> $a['nilai_saw'];
            });

            // Simpan hasil ranking ke database
            foreach ($hasilPerhitungan as $index => $hasil) {
                $ranking = $index + 1;

                // Tentukan status rekomendasi berdasarkan slot
                if ($ranking <= $slot) {
                    $statusRekomendasi = 'rekomendasi';
                } elseif ($ranking <= ($slot * 2)) {
                    $statusRekomendasi = 'cadangan';
                } else {
                    $statusRekomendasi = 'tidak_rekomendasi';
                }

                HasilSAW::updateOrCreate(
                    [
                        'pelamar_id' => $hasil['pelamar_id'],
                        'lowongan_id' => $lowonganId,
                    ],
                    [
                        'nilai_saw' => $hasil['nilai_saw'],
                        'ranking' => $ranking,
                        'status_rekomendasi' => $statusRekomendasi,
                        'detail_perhitungan' => $hasil['detail']
                    ]
                );
            }

            DB::commit();

            return [
                'success' => true,
                'message' => 'Perhitungan SAW berhasil dilakukan',
                'data' => $hasilPerhitungan
            ];
        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Error SAW : ' . $e->getMessage());
            return [
                'success' => false,
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * ============================================
     * METODE TOPSIS
     * ============================================
     * Metode yang memilih alternatif berdasarkan jarak terpendek
     * ke solusi ideal positif dan jarak terjauh dari solusi ideal negatif
     */

    /**
     * Melakukan perhitungan metode TOPSIS untuk lowongan tertentu
     *
     * Langkah-langkah:
     * 1. Membangun matriks keputusan
     * 2. Normalisasi matriks (Euclidean norm)
     * 3. Pembobotan matriks ternormalisasi
     * 4. Menentukan solusi ideal positif (A+) dan negatif (A-)
     * 5. Menghitung jarak Euclidean ke solusi ideal
     * 6. Menghitung nilai preferensi (kedekatan relatif)
     * 7. Mengurutkan dan menyimpan hasil ranking
     */
    public function hitungTOPSIS($lowonganId)
    {
        try {
            DB::beginTransaction();

            // 1. Ambil semua pelamar untuk lowongan ini
            $pelamars = Pelamar::whereHas('pelamarTahapan', function ($q) use ($lowonganId) {
                $q->where('lowongan_id', $lowonganId);
            })->get();

            if ($pelamars->isEmpty()) {
                return ['success' => false, 'message' => 'Tidak ada kandidat untuk diproses'];
            }

            $lowongan = Lowongan::find($lowonganId);
            $slot = $lowongan ? $lowongan->slot : 1;

            $jumlahAlternatif = $pelamars->count();
            $jumlahKriteria = $this->kriterias->count();

            if ($jumlahAlternatif == 0 || $jumlahKriteria == 0) {
                return ['success' => false, 'message' => 'Data alternatif atau kriteria tidak tersedia'];
            }

            // 1. Bangun matriks keputusan
            $this->matrixNilai = array_fill(0, $jumlahAlternatif, array_fill(0, $jumlahKriteria, 0));

            foreach ($pelamars as $i => $pelamar) {
                foreach ($this->kriterias as $j => $kriteria) {
                    $penilaian = PenilaianKandidat::where('pelamar_id', $pelamar->id)
                        ->where('lowongan_id', $lowonganId)
                        ->where('kriteria_id', $kriteria->id)
                        ->first();

                    $this->matrixNilai[$i][$j] = $penilaian ? floatval($penilaian->nilai) : 0;
                }
            }

            // 2. Normalisasi matriks (Euclidean norm)
            $this->normalisasiMatrixTOPSIS($jumlahAlternatif, $jumlahKriteria);

            // 3. Pembobotan matriks ternormalisasi
            $this->hitungMatrixTerbobot($jumlahAlternatif, $jumlahKriteria);

            // 4. Tentukan solusi ideal positif dan negatif
            $solusiIdeal = $this->hitungSolusiIdeal($jumlahKriteria);

            // 5. Hitung jarak ke solusi ideal
            $jarak = $this->hitungJarakSolusi($jumlahAlternatif, $jumlahKriteria, $solusiIdeal);

            // 6. Hitung nilai preferensi
            $nilaiPreferensi = $this->hitungNilaiPreferensi($jumlahAlternatif, $jarak);

            // Siapkan data hasil perhitungan
            $hasilPerhitungan = [];

            $solusiPositifArray = [];
            $solusiNegatifArray = [];

            foreach ($this->kriterias as $j => $kriteria) {
                $solusiPositifArray[$kriteria->kode_kriteria] = $solusiIdeal['positif'][$j];
                $solusiNegatifArray[$kriteria->kode_kriteria] = $solusiIdeal['negatif'][$j];
            }

            foreach ($pelamars as $i => $pelamar) {
                $detailKriteria = [];
                foreach ($this->kriterias as $j => $kriteria) {
                    $detailKriteria[$kriteria->kode_kriteria] = [
                        'nama_kriteria' => $kriteria->nama_kriteria,
                        'atribut' => $kriteria->atribut,
                        'bobot' => $kriteria->bobot,
                        'nilai_mentah' => $this->matrixNilai[$i][$j],
                        'nilai_normalisasi' => round($this->matrixNormalisasi[$i][$j], 4),
                        'nilai_terbobot' => round($this->matrixTerbobot[$i][$j], 4),
                    ];
                }

                $hasilPerhitungan[] = [
                    'pelamar_id' => $pelamar->id,
                    'nilai_topsis' => round($nilaiPreferensi[$i], 4),
                    'jarak_positif' => round($jarak['positif'][$i], 4),
                    'jarak_negatif' => round($jarak['negatif'][$i], 4),
                    'detail_kriteria' => $detailKriteria,
                    'solusi_ideal_positif' => $solusiPositifArray,
                    'solusi_ideal_negatif' => $solusiNegatifArray,
                ];
            }

            // 7. Urutkan dari nilai preferensi tertinggi ke terendah
            usort($hasilPerhitungan, function ($a, $b) {
                return $b['nilai_topsis'] <=> $a['nilai_topsis'];
            });

            // Simpan hasil ranking ke database
            foreach ($hasilPerhitungan as $index => $hasil) {
                $ranking = $index + 1;

                if ($ranking <= $slot) {
                    $statusRekomendasi = 'rekomendasi';
                } elseif ($ranking <= ($slot * 2)) {
                    $statusRekomendasi = 'cadangan';
                } else {
                    $statusRekomendasi = 'tidak_rekomendasi';
                }

                HasilTOPSIS::updateOrCreate(
                    [
                        'pelamar_id' => $hasil['pelamar_id'],
                        'lowongan_id' => $lowonganId,
                    ],
                    [
                        'nilai_topsis' => $hasil['nilai_topsis'],
                        'ranking' => $ranking,
                        'status_rekomendasi' => $statusRekomendasi,
                        'detail_perhitungan' => [
                            'jarak_positif' => $hasil['jarak_positif'],
                            'jarak_negatif' => $hasil['jarak_negatif'],
                            'detail_kriteria' => $hasil['detail_kriteria'],
                            'solusi_ideal_positif' => $hasil['solusi_ideal_positif'],
                            'solusi_ideal_negatif' => $hasil['solusi_ideal_negatif'],
                        ]
                    ]
                );
            }

            DB::commit();

            return [
                'success' => true,
                'message' => 'Perhitungan TOPSIS berhasil dilakukan',
                'data' => $hasilPerhitungan
            ];
        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Error TOPSIS: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Gagal menghitung TOPSIS: ' . $e->getMessage()];
        }
    }

    /**
     * ============================================
     * FUNGSI PEMBANTU TOPSIS
     * ============================================
     */

    /**
     * Melakukan normalisasi matriks menggunakan metode Euclidean norm
     * Rumus: r_ij = x_ij / sqrt(sum(x_ij^2))
     */
    private function normalisasiMatrixTOPSIS($jumlahAlternatif, $jumlahKriteria)
    {
        $this->matrixNormalisasi = array_fill(0, $jumlahAlternatif, array_fill(0, $jumlahKriteria, 0));

        for ($j = 0; $j < $jumlahKriteria; $j++) {
            // Hitung akar dari jumlah kuadrat
            $jumlahKuadrat = 0;
            for ($i = 0; $i < $jumlahAlternatif; $i++) {
                $jumlahKuadrat += pow($this->matrixNilai[$i][$j], 2);
            }
            $akarJumlahKuadrat = sqrt($jumlahKuadrat);

            // Normalisasi: bagi setiap nilai dengan akar jumlah kuadrat
            for ($i = 0; $i < $jumlahAlternatif; $i++) {
                if ($akarJumlahKuadrat != 0) {
                    $this->matrixNormalisasi[$i][$j] = $this->matrixNilai[$i][$j] / $akarJumlahKuadrat;
                } else {
                    $this->matrixNormalisasi[$i][$j] = 0;
                }
            }
        }
    }

    /**
     * Menghitung matriks terbobot dengan mengalikan nilai normalisasi dengan bobot
     * Rumus: v_ij = w_j * r_ij
     */
    private function hitungMatrixTerbobot($jumlahAlternatif, $jumlahKriteria)
    {
        // Normalisasi bobot agar total = 1
        $totalBobot = $this->kriterias->sum('bobot');
        $this->matrixTerbobot = array_fill(0, $jumlahAlternatif, array_fill(0, $jumlahKriteria, 0));

        for ($i = 0; $i < $jumlahAlternatif; $i++) {
            for ($j = 0; $j < $jumlahKriteria; $j++) {
                $bobotNormalisasi = $this->kriterias[$j]->bobot / $totalBobot;
                $this->matrixTerbobot[$i][$j] = $this->matrixNormalisasi[$i][$j] * $bobotNormalisasi;
            }
        }
    }

    /**
     * Menentukan solusi ideal positif (A+) dan negatif (A-)
     * - Benefit: A+ = max, A- = min
     * - Cost: A+ = min, A- = max
     */
    private function hitungSolusiIdeal($jumlahKriteria)
    {
        $solusiIdeal = [
            'positif' => array_fill(0, $jumlahKriteria, 0),
            'negatif' => array_fill(0, $jumlahKriteria, 0)
        ];
        $jumlahAlternatif = count($this->matrixTerbobot);

        for ($j = 0; $j < $jumlahKriteria; $j++) {
            $nilaiTerbobot = [];
            for ($i = 0; $i < $jumlahAlternatif; $i++) {
                $nilaiTerbobot[] = $this->matrixTerbobot[$i][$j];
            }

            // Tentukan solusi ideal berdasarkan atribut (benefit/cost)
            if ($this->kriterias[$j]->atribut == 'benefit') {
                $solusiIdeal['positif'][$j] = max($nilaiTerbobot);
                $solusiIdeal['negatif'][$j] = min($nilaiTerbobot);
            } else {
                $solusiIdeal['positif'][$j] = min($nilaiTerbobot);
                $solusiIdeal['negatif'][$j] = max($nilaiTerbobot);
            }
        }

        return $solusiIdeal;
    }

    /**
     * Menghitung jarak Euclidean setiap alternatif ke solusi ideal
     * Rumus jarak: D_i = sqrt(sum((v_ij - A_j)^2))
     */
    private function hitungJarakSolusi($jumlahAlternatif, $jumlahKriteria, $solusiIdeal)
    {
        $jarak = [
            'positif' => array_fill(0, $jumlahAlternatif, 0),
            'negatif' => array_fill(0, $jumlahAlternatif, 0)
        ];

        for ($i = 0; $i < $jumlahAlternatif; $i++) {
            $jarakPositif = 0;
            $jarakNegatif = 0;

            for ($j = 0; $j < $jumlahKriteria; $j++) {
                // Jarak ke solusi ideal positif
                $jarakPositif += pow($this->matrixTerbobot[$i][$j] - $solusiIdeal['positif'][$j], 2);
                // Jarak ke solusi ideal negatif
                $jarakNegatif += pow($this->matrixTerbobot[$i][$j] - $solusiIdeal['negatif'][$j], 2);
            }

            $jarak['positif'][$i] = sqrt($jarakPositif);
            $jarak['negatif'][$i] = sqrt($jarakNegatif);
        }

        return $jarak;
    }

    /**
     * Menghitung nilai preferensi (kedekatan relatif) setiap alternatif
     * Rumus: C_i = D_i^- / (D_i^+ + D_i^-)
     * Semakin tinggi nilai (mendekati 1), semakin baik alternatif
     */
    private function hitungNilaiPreferensi($jumlahAlternatif, $jarak)
    {
        $nilaiPreferensi = array_fill(0, $jumlahAlternatif, 0);

        for ($i = 0; $i < $jumlahAlternatif; $i++) {
            $totalJarak = $jarak['positif'][$i] + $jarak['negatif'][$i];
            if ($totalJarak > 0) {
                $nilaiPreferensi[$i] = $jarak['negatif'][$i] / $totalJarak;
            } else {
                $nilaiPreferensi[$i] = 0;
            }
        }

        return $nilaiPreferensi;
    }

    /**
     * ============================================
     * FUNGSI AKSES DATA
     * ============================================
     */

    /**
     * Mengambil hasil ranking SAW untuk lowongan tertentu
     * Data diurutkan dari ranking terbaik (terkecil) ke terburuk (terbesar)
     */
    public function getRankingSAW($lowonganId)
    {
        return HasilSAW::with(['pelamar'])
            ->where('lowongan_id', $lowonganId)
            ->orderBy('ranking', 'asc')
            ->get();
    }

    /**
     * Mengambil hasil ranking TOPSIS untuk lowongan tertentu
     * Data diurutkan dari ranking terbaik (terkecil) ke terburuk (terbesar)
     */
    public function getRankingTOPSIS($lowonganId)
    {
        return HasilTOPSIS::with(['pelamar'])
            ->where('lowongan_id', $lowonganId)
            ->orderBy('ranking', 'asc')
            ->get();
    }

    /**
     * ============================================
     * FUNGSI APPROVE KANDIDAT
     * ============================================
     */

    /**
     * Menyetujui kandidat untuk masuk ke tahap offering
     * Memperbarui status pelamar dan slot lowongan
     */
    public function approveKandidat($pelamarId, $lowonganId, $metode, $catatan, $userId)
    {
        try {
            DB::beginTransaction();

            // Validasi slot lowongan
            $lowongan = Lowongan::find($lowonganId);

            if (!$lowongan->isSlotAvailable()) {
                return ['success' => false, 'message' => 'Slot lowongan sudah penuh'];
            }

            // Ambil hasil perhitungan dari metode yang dipilih
            $hasilSAW = HasilSAW::where('pelamar_id', $pelamarId)
                ->where('lowongan_id', $lowonganId)
                ->first();

            $hasilTOPSIS = HasilTOPSIS::where('pelamar_id', $pelamarId)
                ->where('lowongan_id', $lowonganId)
                ->first();

            // Update status pelamar di tahapan wawancara
            $pelamarTahapan = PelamarTahapan::where('pelamar_id', $pelamarId)
                ->where('lowongan_id', $lowonganId)
                ->whereHas('tahapan', function ($q) {
                    $q->where('nama_tahapan', 'like', '%wawancara%');
                })
                ->first();

            if ($pelamarTahapan) {
                $pelamarTahapan->spk_status = 'approved';
                $pelamarTahapan->nilai_akhir_spk = $metode == 'saw' ? $hasilSAW->nilai_saw : $hasilTOPSIS->nilai_topsis;
                $pelamarTahapan->metode_terbaik = $metode;
                $pelamarTahapan->catatan_spk = $catatan;
                $pelamarTahapan->tanggal_approval = now();
                $pelamarTahapan->approved_by = $userId;
                $pelamarTahapan->save();

                // Update status lowongan jika slot terisi penuh
                $lowongan->updateStatusIfNeeded();
            }

            DB::commit();

            return ['success' => true, 'message' => 'Kandidat berhasil di-approve ke tahap offering'];
        } catch (\Exception $e) {
            DB::rollback();
            return ['success' => false, 'message' => 'Gagal approve kandidat: ' . $e->getMessage()];
        }
    }
}
