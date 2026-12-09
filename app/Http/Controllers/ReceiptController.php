<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Setting;
use App\Models\Receipt;
use App\Helpers\SimpleXlsxExporter;
use App\Helpers\TerbilangHelper;

class ReceiptController extends Controller
{
    private function nextNomorBukti(string $tahun): string
    {
        $lastReceipt = Receipt::where('tahun_anggaran', $tahun)->orderBy('id', 'desc')->first();
        $nextId = 1;
        if ($lastReceipt && preg_match('/^(\d+)\//', $lastReceipt->nomor_bukti, $matches)) {
            $nextId = intval($matches[1]) + 1;
        }

        return str_pad($nextId, 3, '0', STR_PAD_LEFT) . '/BOS/' . $tahun;
    }

    public function index()
    {
        $setting = Setting::firstOrCreate(['id' => 1], [
            'tahun_anggaran' => date('Y'),
            'nama_madrasah' => 'Madrasah',
            'alamat' => '',
            'sumber_dana' => '',
            'total_pagu_anggaran' => 0,
            'nama_kepala' => '',
            'nip_kepala' => '',
            'nama_bendahara' => '',
            'nip_bendahara' => ''
        ]);

        $tahun = (string) ($setting->tahun_anggaran ?: date('Y'));
        $receipts = Receipt::where('tahun_anggaran', $tahun)->orderBy('id', 'desc')->take(5)->get();

        if (request()->filled('edit_id')) {
            $editReceipt = Receipt::find(request('edit_id'));
            if ($editReceipt && !$receipts->contains('id', $editReceipt->id)) {
                $receipts->push($editReceipt);
            }
        }

        $next_nomor_bukti = $this->nextNomorBukti($tahun);
        $total_pengeluaran = (int) Receipt::where('tahun_anggaran', $tahun)->sum('jumlah');

        return view('receipts.index', compact('setting', 'receipts', 'next_nomor_bukti', 'total_pengeluaran'));
    }

    public function storeSetting(Request $request)
    {
        $setting = Setting::firstOrCreate(['id' => 1]);

        $data = $request->all();
        if (empty($data['nip_kepala'])) {
            $data['nip_kepala'] = ' -';
        }
        if (empty($data['nip_bendahara'])) {
            $data['nip_bendahara'] = ' -';
        }

        $setting->update($data);

        $tahun = (string) ($setting->tahun_anggaran ?: date('Y'));

        return response()->json([
            'success' => true,
            'receipts' => Receipt::where('tahun_anggaran', $tahun)->orderBy('id', 'desc')->take(5)->get(),
            'next_nomor_bukti' => $this->nextNomorBukti($tahun),
            'total_pengeluaran' => (int) Receipt::where('tahun_anggaran', $tahun)->sum('jumlah'),
        ]);
    }

    public function list(Request $request)
    {
        $setting = Setting::first();
        $activeYear = (string) ($setting?->tahun_anggaran ?: date('Y'));

        $availableYears = Receipt::query()
            ->whereNotNull('tahun_anggaran')
            ->where('tahun_anggaran', '!=', '')
            ->distinct()
            ->pluck('tahun_anggaran')
            ->map(fn ($y) => (string) $y)
            ->push($activeYear)
            ->unique()
            ->sortDesc()
            ->values();

        $selectedYear = $request->filled('tahun_anggaran')
            ? (string) $request->input('tahun_anggaran')
            : $activeYear;

        if (!$availableYears->contains($selectedYear)) {
            $availableYears = $availableYears->push($selectedYear)->sortDesc()->values();
        }

        $query = Receipt::where('tahun_anggaran', $selectedYear)->orderBy('id', 'desc');
        $search = $request->search;

        if ($request->filled('search')) {
            $query->where(function($q) use ($search) {
                $q->where('nama_penerima', 'like', "%{$search}%")
                  ->orWhere('nomor_bukti', 'like', "%{$search}%")
                  ->orWhere('tanggal', 'like', "%{$search}%")
                  ->orWhere('jumlah', 'like', "%{$search}%")
                  ->orWhere('untuk_pembayaran', 'like', "%{$search}%");
            });
        }

        // Limit to 25 per page as requested by user
        $receipts = $query->paginate(25)->withQueryString();

        return view('receipts.list', compact('receipts', 'search', 'availableYears', 'selectedYear'));
    }

    public function exportExcel(Request $request)
    {
        $setting = Setting::first();
        $tahun = (string) ($request->input('tahun_anggaran') ?: ($setting?->tahun_anggaran ?: date('Y')));
        $namaMadrasah = (string) ($setting?->nama_madrasah ?: 'Madrasah');

        $receipts = Receipt::where('tahun_anggaran', $tahun)->orderBy('id', 'asc')->get();
        $xlsxPath = SimpleXlsxExporter::exportReceipts($receipts, $namaMadrasah, $tahun);
        $safeYear = preg_replace('/[^A-Za-z0-9_-]/', '', $tahun) ?: date('Y');

        return response()->download(
            $xlsxPath,
            "kuitansi-bos-{$safeYear}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend(true);
    }

    public function storeReceipt(Request $request)
    {
        $request->validate([
            'sudah_terima_dari' => 'required',
            'jumlah' => 'required|numeric|min:1',
            'untuk_pembayaran' => 'required',
            'tanggal' => 'required|date'
        ]);

        $setting = Setting::first();

        if (!$setting || empty($setting->nama_madrasah) || empty($setting->tahun_anggaran) || !isset($setting->total_pagu_anggaran) || empty($setting->alamat) || empty($setting->sumber_dana) || empty($setting->nama_kepala) || empty($setting->nama_bendahara)) {
            return response()->json([
                'success' => false,
                'message' => 'Silakan isi dan simpan SEMUA data pada tab Pengaturan terlebih dahulu sebelum membuat kuitansi.'
            ], 422);
        }

        $tahun = (string) ($setting->tahun_anggaran ?: date('Y'));

        if (Receipt::where('tahun_anggaran', $tahun)->sum('jumlah') + $request->jumlah > $setting->total_pagu_anggaran) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak dapat membuat kuitansi karena saldo anggaran tidak mencukupi (minus).'
            ], 422);
        }
        
        if ($request->filled('nomor_bukti')) {
            $nomor_bukti = $request->nomor_bukti;
        } else {
            $nomor_bukti = $this->nextNomorBukti($tahun);
        }

        if (Receipt::where('nomor_bukti', $nomor_bukti)->exists()) {
            return response()->json(['message' => 'Kuitansi dengan Nomor Bukti ' . $nomor_bukti . ' sudah ada di database! Silakan hapus data kuitansi lama atau ubah tahun anggaran.'], 422);
        }

        $receipt = new Receipt($request->except(['_token', 'nomor_bukti', 'tahun_anggaran']));
        $receipt->nomor_bukti = $nomor_bukti;
        $receipt->tahun_anggaran = $tahun;
        $receipt->terbilang = TerbilangHelper::format($request->jumlah);
        
        if (!$receipt->sumber_dana && $setting) {
            $receipt->sumber_dana = $setting->sumber_dana;
        }

        $receipt->save();

        $next_nomor_bukti_baru = $this->nextNomorBukti($tahun);

        return response()->json([
            'success' => true, 
            'receipt' => $receipt,
            'print_url' => url('/receipts/' . $receipt->id . '/print'),
            'next_nomor_bukti' => $next_nomor_bukti_baru
        ]);
    }

    public function update(Request $request, $id)
    {
        $receipt = Receipt::findOrFail($id);
        $request->validate([
            'jumlah' => 'required|numeric|min:1',
            'untuk_pembayaran' => 'required',
            'tanggal' => 'required|date'
        ]);

        $setting = Setting::first();
        $receiptYear = (string) ($receipt->tahun_anggaran ?: ($setting?->tahun_anggaran ?? date('Y')));
        if (!$setting || (string) $setting->tahun_anggaran === $receiptYear) {
            $totalPagu = $setting?->total_pagu_anggaran ?? 0;
            $pengeluaranLain = Receipt::where('tahun_anggaran', $receiptYear)
                ->where('id', '!=', $receipt->id)
                ->sum('jumlah');
            if ($pengeluaranLain + $request->jumlah > $totalPagu) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tidak dapat memperbarui kuitansi karena saldo anggaran tidak mencukupi (minus).'
                ], 422);
            }
        }

        $receipt->update($request->only(['nama_penerima', 'tanggal', 'jumlah', 'untuk_pembayaran']));
        $receipt->terbilang = TerbilangHelper::format($receipt->jumlah);
        $receipt->save();

        return response()->json([
            'success' => true, 
            'receipt' => $receipt,
            'print_url' => url('/receipts/' . $receipt->id . '/print')
        ]);
    }

    public function print($id)
    {
        $receipt = Receipt::findOrFail($id);
        $setting = Setting::first();
        return view('receipts.print', compact('receipt', 'setting'));
    }
    
    public function printAll(Request $request)
    {
        $setting = Setting::first();
        $tahun = (string) ($request->input('tahun_anggaran') ?: ($setting?->tahun_anggaran ?: date('Y')));
        $receipts = Receipt::where('tahun_anggaran', $tahun)->orderBy('id', 'asc')->get();

        if ($receipts->isEmpty()) {
            return back()->with('error', 'Tidak ada kuitansi untuk dicetak.');
        }

        return view('receipts.print_all', compact('receipts', 'setting', 'tahun'));
    }

    public function destroy($id)
    {
        $receipt = Receipt::findOrFail($id);
        $receipt->delete();

        return response()->json(['success' => true]);
    }

    public function destroyAll(Request $request)
    {
        $setting = Setting::first();
        $tahun = (string) ($request->input('tahun_anggaran') ?: ($setting?->tahun_anggaran ?: date('Y')));

        Receipt::where('tahun_anggaran', $tahun)->delete();
        
        // Only reset pagu anggaran to 0 when deleting the active year's receipts
        if ($setting && (string) $setting->tahun_anggaran === $tahun) {
            $setting->total_pagu_anggaran = 0;
            $setting->save();
        }

        return response()->json(['success' => true]);
    }
}
