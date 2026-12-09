<?php

namespace Tests\Feature;

use App\Models\Receipt;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReceiptFindingsTest extends TestCase
{
    use RefreshDatabase;

    private function seedValidSetting(int $pagu = 1000000): Setting
    {
        return Setting::create([
            'tahun_anggaran' => '2026',
            'nama_madrasah' => 'MIS Fathul Munir',
            'alamat' => 'Jl. Sangaji Utara',
            'sumber_dana' => 'APBN - BOS',
            'total_pagu_anggaran' => $pagu,
            'nama_kepala' => 'Kepala Madrasah',
            'nip_kepala' => '123',
            'nama_bendahara' => 'Bendahara Madrasah',
            'nip_bendahara' => '456',
        ]);
    }

    public function test_cannot_store_receipt_when_amount_exceeds_remaining_budget(): void
    {
        $user = User::factory()->create();
        $this->seedValidSetting(1000000);

        Receipt::create([
            'nomor_bukti' => '001/BOS/2026',
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'jumlah' => 700000,
            'terbilang' => 'Tujuh ratus ribu Rupiah',
            'untuk_pembayaran' => 'Belanja 1',
            'sumber_dana' => 'APBN - BOS',
            'tanggal' => '2026-08-01',
        ]);

        $response = $this->actingAs($user)->postJson('/receipts', [
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'jumlah' => 400000,
            'untuk_pembayaran' => 'Belanja Melebihi Pagu',
            'tanggal' => '2026-08-02',
        ]);

        $response->assertStatus(422)
            ->assertJson(['success' => false]);
        $this->assertDatabaseCount('receipts', 1);

        // Exact remaining balance (300000) should succeed
        $okResponse = $this->actingAs($user)->postJson('/receipts', [
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'jumlah' => 300000,
            'untuk_pembayaran' => 'Belanja Pas Sisa Pagu',
            'tanggal' => '2026-08-02',
        ]);

        $okResponse->assertOk()->assertJson(['success' => true]);
        $this->assertDatabaseCount('receipts', 2);
    }

    public function test_cannot_update_receipt_when_new_amount_exceeds_remaining_budget(): void
    {
        $user = User::factory()->create();
        $this->seedValidSetting(1000000);

        Receipt::create([
            'nomor_bukti' => '001/BOS/2026',
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'jumlah' => 600000,
            'terbilang' => 'Enam ratus ribu Rupiah',
            'untuk_pembayaran' => 'Belanja 1',
            'sumber_dana' => 'APBN - BOS',
            'tanggal' => '2026-08-01',
        ]);

        $receipt2 = Receipt::create([
            'nomor_bukti' => '002/BOS/2026',
            'sudah_terima_dari' => 'Bendahara Madrasah',
            'jumlah' => 300000,
            'terbilang' => 'Tiga ratus ribu Rupiah',
            'untuk_pembayaran' => 'Belanja 2',
            'sumber_dana' => 'APBN - BOS',
            'tanggal' => '2026-08-02',
        ]);

        // Max allowed for receipt2 is 1,000,000 - 600,000 = 400,000
        $response = $this->actingAs($user)->putJson("/receipts/{$receipt2->id}", [
            'jumlah' => 450000,
            'untuk_pembayaran' => 'Belanja 2 Over',
            'tanggal' => '2026-08-02',
        ]);

        $response->assertStatus(422)
            ->assertJson(['success' => false]);
        $this->assertEquals(300000, $receipt2->fresh()->jumlah);

        // Updating within remaining budget (400,000) succeeds
        $okResponse = $this->actingAs($user)->putJson("/receipts/{$receipt2->id}", [
            'jumlah' => 400000,
            'untuk_pembayaran' => 'Belanja 2 Pas',
            'tanggal' => '2026-08-02',
        ]);

        $okResponse->assertOk()->assertJson(['success' => true]);
        $this->assertEquals(400000, $receipt2->fresh()->jumlah);
    }

    public function test_index_view_fixes_edit_nomor_bukti_toast_order_and_empty_colspan(): void
    {
        $user = User::factory()->create();
        $this->seedValidSetting();

        $response = $this->actingAs($user)->get('/');

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringNotContainsString('colspan="5"', $html);
        $this->assertStringContainsString('colspan="6"', $html);
        $this->assertStringContainsString('this.receipt.nomor_bukti = item.nomor_bukti', $html);

        // Toast title must not read this.isEditing AFTER this.cancelEdit() resets it
        $toastPos = strpos($html, "Kuitansi diperbarui!");
        $cancelPos = strpos($html, 'this.cancelEdit();');
        $this->assertNotFalse($toastPos);
        $this->assertNotFalse($cancelPos);
        $this->assertLessThan($cancelPos, $toastPos, 'Toast should fire (or capture editing state) before cancelEdit() resets isEditing');
    }

    public function test_list_view_colspan_and_print_layout_title_typo_are_fixed(): void
    {
        $user = User::factory()->create();

        $listResponse = $this->actingAs($user)->get('/receipts/list');
        $listResponse->assertOk();
        $listHtml = $listResponse->getContent();

        $this->assertStringNotContainsString('colspan="5"', $listHtml);
        $this->assertStringContainsString('colspan="6"', $listHtml);

        $printLayoutHtml = view('layouts.print')->render();
        $this->assertStringNotContainsString('Cetak Kukuitansi', $printLayoutHtml);
        $this->assertStringContainsString('<title>Cetak Kuitansi</title>', $printLayoutHtml);
    }
}
