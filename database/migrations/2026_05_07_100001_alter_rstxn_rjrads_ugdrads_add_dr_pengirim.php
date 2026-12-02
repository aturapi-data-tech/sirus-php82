<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // Guard hasTable/hasColumn: tabel Oracle lama tidak ada di DB uji SQLite (php artisan test).
    private const TABEL = ['rstxn_rjrads', 'rstxn_ugdrads'];

    public function up(): void
    {
        foreach (self::TABEL as $tabel) {
            if (! Schema::hasTable($tabel) || Schema::hasColumn($tabel, 'dr_pengirim')) {
                continue;
            }
            Schema::table($tabel, function (Blueprint $table) {
                $table->string('dr_pengirim', 1000)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABEL as $tabel) {
            if (! Schema::hasTable($tabel) || ! Schema::hasColumn($tabel, 'dr_pengirim')) {
                continue;
            }
            Schema::table($tabel, function (Blueprint $table) {
                $table->dropColumn('dr_pengirim');
            });
        }
    }
};
