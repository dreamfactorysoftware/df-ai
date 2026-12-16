<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * audit_webhook_auth_header is stored encrypted, like api_key. Widen the column
 * to fit the ciphertext and convert existing rows.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('ai_connection_config', function (Blueprint $table) {
            $table->text('audit_webhook_auth_header')->nullable()->change();
        });

        // A value that decrypts is already ciphertext (a rerun, or saved by the
        // new code before this migration ran), so leave it.
        $this->rewrite(fn(string $value) => $this->isEncrypted($value) ? $value : Crypt::encrypt($value));
    }

    public function down(): void
    {
        // Fail before anything is changed when a value no longer fits.
        $rows = DB::table('ai_connection_config')->whereNotNull('audit_webhook_auth_header')->pluck('audit_webhook_auth_header');
        foreach ($rows as $value) {
            if ($this->isEncrypted($value) && mb_strlen(Crypt::decrypt($value)) > 1024) {
                throw new \RuntimeException(
                    'ai_connection_config holds an audit webhook auth header longer than 1024 characters. Shorten or clear it, then roll back.'
                );
            }
        }

        $this->rewrite(fn(string $value) => $this->isEncrypted($value) ? Crypt::decrypt($value) : $value);

        Schema::table('ai_connection_config', function (Blueprint $table) {
            $table->string('audit_webhook_auth_header', 1024)->nullable()->change();
        });
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decrypt($value);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function rewrite(callable $transform): void
    {
        $rows = DB::table('ai_connection_config')->whereNotNull('audit_webhook_auth_header')->get(['service_id', 'audit_webhook_auth_header']);
        foreach ($rows as $row) {
            DB::table('ai_connection_config')->where('service_id', $row->service_id)->update([
                'audit_webhook_auth_header' => $transform($row->audit_webhook_auth_header),
            ]);
        }
    }
};
