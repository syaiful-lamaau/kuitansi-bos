<?php

namespace Tests\Feature;

use App\Models\Receipt;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class MultiYearAndExportTest extends TestCase
{
    use RefreshDatabase;

    private function seedSetting(string $tahun = '2026', int $pagu = 5000000): Setting
    {
        return Setting::create([
            'tahun_anggaran' => $tahun,
            'nama_madrasah' => 'MIS Fathul Munir',
            'alamat' => 'Jl. Sangaji Utara',
            'sumber_dana' => 'APBN - BOS',
            'total_pagu_anggaran' => $pagu,
            'nama_kepala' => 'Sutisna Abdullatief, S.Pd.I',
            'nip_kepala' => '196804101999031001',
            'nama_bendahara' => 'Jon Hasan, S.Pd.I',
            'nip_bendahara' => '196704201998011001',
        ]);
    }

    public function test_can_change_tahun_anggaran_without_deleting_old_receipts_and_scopes_numbering_and_budget(): void
    {
        $user = User::factory()->create();
        $setting = $this->seedSetting('2026', 1000000);

        // Create receipt in 2026 using full budget
        $res2026 = $this->actingAs($user)->postJson('/receipts', [
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'jumlah' => 1000000,
            'untuk_pembayaran' => 'Belanja 2026 Habis',
            'tanggal' => '2026-06-15',
        ]);
        $res2026->assertOk();
        $this->assertDatabaseHas('receipts', [
            'nomor_bukti' => '001/BOS/2026',
            'tahun_anggaran' => '2026',
            'jumlah' => 1000000,
        ]);

        // Switch setting to 2027 without deleting 2026 receipts
        $switchRes = $this->actingAs($user)->postJson('/settings', array_merge(
            $setting->toArray(),
            ['tahun_anggaran' => '2027', 'total_pagu_anggaran' => 2000000]
        ));
        $switchRes->assertOk()->assertJson([
            'success' => true,
            'next_nomor_bukti' => '001/BOS/2027',
            'total_pengeluaran' => 0,
        ]);

        // Create receipt in 2027: numbering restarts at 001/BOS/2027 and 2026 expenses do not block 2027 budget
        $res2027 = $this->actingAs($user)->postJson('/receipts', [
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'jumlah' => 1500000,
            'untuk_pembayaran' => 'Belanja 2027 Baru',
            'tanggal' => '2027-01-10',
        ]);
        $res2027->assertOk()->assertJsonPath('receipt.nomor_bukti', '001/BOS/2027');
        $this->assertDatabaseCount('receipts', 2);
    }

    public function test_list_filters_by_tahun_anggaran_and_defaults_to_active_year(): void
    {
        $user = User::factory()->create();
        $this->seedSetting('2026', 5000000);

        Receipt::create([
            'nomor_bukti' => '001/BOS/2025',
            'tahun_anggaran' => '2025',
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'jumlah' => 250000,
            'terbilang' => 'Dua ratus lima puluh ribu Rupiah',
            'untuk_pembayaran' => 'Arsip Kertas 2025',
            'sumber_dana' => 'APBN - BOS',
            'tanggal' => '2025-11-10',
        ]);

        Receipt::create([
            'nomor_bukti' => '001/BOS/2026',
            'tahun_anggaran' => '2026',
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'jumlah' => 500000,
            'terbilang' => 'Lima ratus ribu Rupiah',
            'untuk_pembayaran' => 'Belanja Aktif 2026',
            'sumber_dana' => 'APBN - BOS',
            'tanggal' => '2026-03-10',
        ]);

        // Default list shows active year (2026)
        $defaultRes = $this->actingAs($user)->get('/receipts/list');
        $defaultRes->assertOk();
        $defaultRes->assertSee('Belanja Aktif 2026');
        $defaultRes->assertDontSee('Arsip Kertas 2025');

        // Filtering by 2025 shows only 2025
        $archiveRes = $this->actingAs($user)->get('/receipts/list?tahun_anggaran=2025');
        $archiveRes->assertOk();
        $archiveRes->assertSee('Arsip Kertas 2025');
        $archiveRes->assertDontSee('Belanja Aktif 2026');
    }

    public function test_print_all_and_delete_all_only_affect_selected_tahun_anggaran(): void
    {
        $user = User::factory()->create();
        $setting = $this->seedSetting('2026', 5000000);

        Receipt::create([
            'nomor_bukti' => '001/BOS/2025',
            'tahun_anggaran' => '2025',
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'jumlah' => 250000,
            'terbilang' => 'Dua ratus lima puluh ribu Rupiah',
            'untuk_pembayaran' => 'Item Tahun 2025',
            'sumber_dana' => 'APBN - BOS',
            'tanggal' => '2025-11-10',
        ]);

        Receipt::create([
            'nomor_bukti' => '001/BOS/2026',
            'tahun_anggaran' => '2026',
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'jumlah' => 400000,
            'terbilang' => 'Empat ratus ribu Rupiah',
            'untuk_pembayaran' => 'Item Tahun 2026',
            'sumber_dana' => 'APBN - BOS',
            'tanggal' => '2026-03-10',
        ]);

        // Print all for 2025 only renders 2025 receipt
        $printRes = $this->actingAs($user)->get('/receipts/print-all?tahun_anggaran=2025');
        $printRes->assertOk();
        $printRes->assertSee('Item Tahun 2025');
        $printRes->assertDontSee('Item Tahun 2026');

        // Delete all for archived year 2025 keeps 2026 intact and keeps active pagu intact
        $delRes = $this->actingAs($user)->deleteJson('/receipts/delete-all?tahun_anggaran=2025');
        $delRes->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseMissing('receipts', ['tahun_anggaran' => '2025']);
        $this->assertDatabaseHas('receipts', ['tahun_anggaran' => '2026']);
        $this->assertEquals(5000000, $setting->fresh()->total_pagu_anggaran);
    }

    public function test_export_excel_generates_valid_xlsx_scoped_to_selected_tahun_anggaran(): void
    {
        $user = User::factory()->create();
        $this->seedSetting('2026', 5000000);

        Receipt::create([
            'nomor_bukti' => '001/BOS/2025',
            'tahun_anggaran' => '2025',
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'nama_penerima' => 'Toko Buku & Alat <Makmur>',
            'jumlah' => 350000,
            'terbilang' => 'Tiga ratus lima puluh ribu Rupiah',
            'untuk_pembayaran' => "Pembelian ATK & Kertas\nSemester 1",
            'sumber_dana' => 'APBN - BOS',
            'tanggal' => '2025-07-15',
        ]);

        Receipt::create([
            'nomor_bukti' => '002/BOS/2025',
            'tahun_anggaran' => '2025',
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'nama_penerima' => null,
            'jumlah' => 150000,
            'terbilang' => 'Seratus lima puluh ribu Rupiah',
            'untuk_pembayaran' => 'Konsumsi Rapat Guru',
            'sumber_dana' => 'APBN - BOS',
            'tanggal' => '2025-08-20',
        ]);

        Receipt::create([
            'nomor_bukti' => '001/BOS/2026',
            'tahun_anggaran' => '2026',
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'nama_penerima' => 'CV Tahun Depan',
            'jumlah' => 900000,
            'terbilang' => 'Sembilan ratus ribu Rupiah',
            'untuk_pembayaran' => 'Tidak Boleh Ikut Export 2025',
            'sumber_dana' => 'APBN - BOS',
            'tanggal' => '2026-02-01',
        ]);

        $response = $this->actingAs($user)->get('/receipts/export?tahun_anggaran=2025');
        $response->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $response->headers->get('content-type')
        );
        $this->assertStringContainsString(
            'kuitansi-bos-2025.xlsx',
            (string) $response->headers->get('content-disposition')
        );

        $file = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($file) === true, 'Response file must be a valid ZIP/XLSX archive');

        $expectedParts = [
            '[Content_Types].xml',
            '_rels/.rels',
            'xl/_rels/workbook.xml.rels',
            'xl/workbook.xml',
            'xl/styles.xml',
            'xl/worksheets/sheet1.xml',
        ];
        foreach ($expectedParts as $part) {
            $xmlContent = $zip->getFromName($part);
            $this->assertNotFalse($xmlContent, "Missing XLSX part: {$part}");
            $this->assertNotFalse(simplexml_load_string($xmlContent), "Malformed XML in XLSX part: {$part}");
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        // Verify kop, expected 5 headers, 2025 rows, default empty recipient text, total 500000, and exclusion of 2026 row
        $this->assertStringContainsString('MIS Fathul Munir', $sheetXml);
        $this->assertStringContainsString('2025', $sheetXml);
        $this->assertStringContainsString('Nomor Bukti', $sheetXml);
        $this->assertStringContainsString('Tanggal', $sheetXml);
        $this->assertStringContainsString('Penerima Uang', $sheetXml);
        $this->assertStringContainsString('Jumlah Uang', $sheetXml);
        $this->assertStringContainsString('Untuk Pembayaran', $sheetXml);

        $this->assertStringContainsString('001/BOS/2025', $sheetXml);
        $this->assertStringContainsString('15/07/2025', $sheetXml);
        $this->assertStringContainsString('Toko Buku &amp; Alat &lt;Makmur&gt;', $sheetXml);
        $this->assertStringContainsString('ditulis di tempat', $sheetXml);
        $this->assertStringContainsString('<v>500000</v>', $sheetXml);
        $this->assertStringNotContainsString('Tidak Boleh Ikut Export 2025', $sheetXml);
    }
}
