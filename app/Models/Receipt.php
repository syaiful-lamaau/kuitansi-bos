<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Receipt extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'tanggal' => 'date',
    ];

    protected static function booted(): void
    {
        static::creating(function (Receipt $receipt) {
            if (empty($receipt->tahun_anggaran)) {
                if ($receipt->nomor_bukti && preg_match('/\/(\d{4})$/', $receipt->nomor_bukti, $matches)) {
                    $receipt->tahun_anggaran = $matches[1];
                } elseif ($receipt->tanggal) {
                    $receipt->tahun_anggaran = $receipt->tanggal->format('Y');
                } else {
                    $receipt->tahun_anggaran = (string) date('Y');
                }
            }
        });
    }
}
