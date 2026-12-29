<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_requests', function (Blueprint $table): void {
            $table->unsignedInteger('reopen_count')->default(0);
            $table->timestamp('reopened_at')->nullable();
            $table->foreignId('follow_up_of_requests_id')
                ->nullable()
                ->index('support_requests_follow_up_of_requests_id_index')
                ->constrained('support_requests', 'requests_id')
                ->noActionOnDelete();
        });

        DB::table('support_requests')->update([
            'reopen_count' => DB::raw("(SELECT COUNT(*) FROM request_logs WHERE request_logs.requests_id = support_requests.requests_id AND request_logs.action = 'reopened')"),
            'reopened_at' => DB::raw("(SELECT MAX(request_logs.created_at) FROM request_logs WHERE request_logs.requests_id = support_requests.requests_id AND request_logs.action = 'reopened')"),
        ]);
    }

    public function down(): void
    {
        Schema::table('support_requests', function (Blueprint $table): void {
            $table->dropIndex('support_requests_follow_up_of_requests_id_index');
            $table->dropForeign(['follow_up_of_requests_id']);
        });

        Schema::table('support_requests', function (Blueprint $table): void {
            $table->dropColumn(['reopen_count', 'reopened_at', 'follow_up_of_requests_id']);
        });
    }
};
