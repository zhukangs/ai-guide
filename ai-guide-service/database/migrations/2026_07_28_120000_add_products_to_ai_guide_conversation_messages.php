<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddProductsToAiGuideConversationMessages extends Migration
{
    public function up()
    {
        Schema::table('ai_guide_conversation_messages', function (Blueprint $table) {
            $table->longText('products_json')->nullable()->after('content_format');
        });
    }

    public function down()
    {
        Schema::table('ai_guide_conversation_messages', function (Blueprint $table) {
            $table->dropColumn('products_json');
        });
    }
}
