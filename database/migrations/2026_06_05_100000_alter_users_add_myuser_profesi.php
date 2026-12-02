<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Profesi klinis tetap untuk user multi-role (mis. Perawat + Dokter /
        // Perawat + Manager). Dipakai sebagai identitas profesi saat menulis
        // CPPT/SBAR — sebelumnya diambil dari roles->first() yang urutannya
        // arbitrer sehingga user bisa tercatat dengan profesi yang salah.
        // NULL = otomatis ikut role pertama (perilaku lama).
        if (Schema::hasColumn('users', 'myuser_profesi')) {
            return;
        }
        if (DB::getDriverName() === 'oracle') {
            DB::statement('ALTER TABLE users ADD (myuser_profesi VARCHAR2(30))');

            return;
        }
        // DB uji (SQLite) — sintaks Oracle di atas tidak berlaku.
        Schema::table('users', fn (Blueprint $table) => $table->string('myuser_profesi', 30)->nullable());
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'myuser_profesi')) {
            return;
        }
        if (DB::getDriverName() === 'oracle') {
            DB::statement('ALTER TABLE users DROP COLUMN myuser_profesi');

            return;
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('myuser_profesi'));
    }
};
