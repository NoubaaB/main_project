<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('chat_conversations')) {
            Schema::create('chat_conversations', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('title', 255)->default('New Conversation');
                $table->text('summary')->nullable();
                $table->timestamp('last_message_at')->nullable()->index();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['user_id', 'last_message_at'], 'chat_conversations_user_last_msg_idx');
                $table->index(['user_id', 'deleted_at'], 'chat_conversations_user_deleted_idx');
            });
        }

        if (Schema::hasTable('chat_messages')) {
            // Widen role column safely so both legacy 'agent' and OpenAI-style 'assistant'/'system' work cleanly
            $driver = DB::getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true) && Schema::hasColumn('chat_messages', 'role')) {
                DB::statement("ALTER TABLE `chat_messages` MODIFY COLUMN `role` VARCHAR(32) NOT NULL DEFAULT 'user'");
            } elseif ($driver === 'sqlite' && Schema::hasColumn('chat_messages', 'role')) {
                Schema::table('chat_messages', function (Blueprint $table) {
                    $table->string('role', 32)->default('user')->change();
                });
            }

            Schema::table('chat_messages', function (Blueprint $table) {
                if (!Schema::hasColumn('chat_messages', 'conversation_id')) {
                    $table->string('conversation_id', 64)->nullable()->index()->after('user_id');
                }
                if (!Schema::hasColumn('chat_messages', 'reasoning')) {
                    $table->longText('reasoning')->nullable()->after('text');
                }
                if (!Schema::hasColumn('chat_messages', 'reply_to_id')) {
                    $table->unsignedBigInteger('reply_to_id')->nullable()->index()->after('reasoning');
                }
                if (!Schema::hasColumn('chat_messages', 'metadata')) {
                    $table->longText('metadata')->nullable()->after('reply_to_id');
                }
            });

            if (!$this->indexExists('chat_messages', 'chat_messages_conv_created_idx')) {
                Schema::table('chat_messages', function (Blueprint $table) {
                    $table->index(['conversation_id', 'created_at'], 'chat_messages_conv_created_idx');
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('chat_messages')) {
            if ($this->indexExists('chat_messages', 'chat_messages_conv_created_idx')) {
                Schema::table('chat_messages', function (Blueprint $table) {
                    $table->dropIndex('chat_messages_conv_created_idx');
                });
            }

            Schema::table('chat_messages', function (Blueprint $table) {
                $dropCols = [];
                foreach (['metadata', 'reply_to_id', 'reasoning', 'conversation_id'] as $col) {
                    if (Schema::hasColumn('chat_messages', $col)) {
                        $dropCols[] = $col;
                    }
                }
                if (!empty($dropCols)) {
                    $table->dropColumn($dropCols);
                }
            });
        }

        Schema::dropIfExists('chat_conversations');
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $result = DB::select(
                'SELECT COUNT(1) AS cnt FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
                [$table, $indexName]
            );
            return !empty($result) && (int) $result[0]->cnt > 0;
        }

        if ($driver === 'sqlite') {
            $indexes = DB::select("PRAGMA index_list(\"{$table}\")");
            foreach ($indexes as $idx) {
                if (($idx->name ?? '') === $indexName) {
                    return true;
                }
            }
        }

        return false;
    }
};
