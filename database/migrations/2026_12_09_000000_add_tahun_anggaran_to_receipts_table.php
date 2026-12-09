<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->string('tahun_anggaran', 10)->nullable()->after('nomor_bukti')->index();
        });

        $receipts = DB::table('receipts')->select('id', 'nomor_bukti', 'tanggal')->get();
        foreach ($receipts as $row) {
            if ($row->nomor_bukti && preg_match('/\/(\d{4})$/', $row->nomor_bukti, $matches)) {
                $tahun = $matches[1];
            } else {
                $tahun = substr((string) $row->tanggal, 0, 4) ?: date('Y');
            }

            DB::table('receipts')
                ->where('id', $row->id)
                ->update(['tahun_anggaran' => $tahun]);
        }
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropIndex(['tahun_anggaran']);
            $table->dropColumn('tahun_anggaran');
        });
    }
};
