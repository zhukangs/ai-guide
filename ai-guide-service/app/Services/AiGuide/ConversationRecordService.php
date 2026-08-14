<?php

namespace App\Services\AiGuide;

use Illuminate\Support\Facades\DB;

class ConversationRecordService
{
    public function record(array $data): void
    {
        try {
            DB::transaction(function () use ($data) {
                $now = $data['created_at'] ?? now();
                $conversation = DB::table('ai_guide_conversations')->where('session_id', $data['session_id'])->lockForUpdate()->first();
                $conversationId = $conversation ? $conversation->id : DB::table('ai_guide_conversations')->insertGetId(['session_id'=>$data['session_id'],'client_id'=>$data['client_id'] ?: null,'title'=>$this->title($data['input']),'status'=>'active','first_message_at'=>$now,'last_message_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
                $modelCalls = (array) ($data['result']['model_calls'] ?? []);
                $inputTokens=array_sum(array_column($modelCalls,'input_tokens'));$outputTokens=array_sum(array_column($modelCalls,'output_tokens'));$cacheReadTokens=array_sum(array_column($modelCalls,'cache_read_tokens'));$cacheCreationTokens=array_sum(array_column($modelCalls,'cache_creation_tokens'));$totalTokens=array_sum(array_column($modelCalls,'total_tokens'));
                $sources=array_unique(array_column($modelCalls,'token_source'));$tokenSource=empty($modelCalls)?'unavailable':(count($sources)===1?reset($sources):'estimated');
                $requestRecordId=DB::table('ai_guide_conversation_requests')->insertGetId(['conversation_id'=>$conversationId,'request_id'=>$data['request_id'],'mode'=>$data['mode'],'success'=>$data['success'],'first_token_ms'=>$data['first_token_ms']??null,'duration_ms'=>(int)$data['duration_ms'],'input_tokens'=>$inputTokens,'output_tokens'=>$outputTokens,'cache_read_tokens'=>$cacheReadTokens,'cache_creation_tokens'=>$cacheCreationTokens,'total_tokens'=>$totalTokens,'token_source'=>$tokenSource,'error_message'=>$data['error_message']??null,'created_at'=>$now]);
                $sequence=(int)DB::table('ai_guide_conversation_messages')->where('conversation_id',$conversationId)->max('sequence');
                $attachedProducts=$this->normalizeProducts((array)($data['attached_products']??[]));
                $toolProducts=$this->toolProducts((array)($data['result']['tool_calls']??[]));
                $assistantProducts=$this->mergeProducts($attachedProducts,$toolProducts);
                DB::table('ai_guide_conversation_messages')->insert(['conversation_id'=>$conversationId,'request_record_id'=>$requestRecordId,'role'=>'user','content'=>$data['input'],'content_format'=>'plain_text','products_json'=>$this->productsJson($attachedProducts),'sequence'=>++$sequence,'created_at'=>$now]);
                if(!empty($data['result']['reply'])) DB::table('ai_guide_conversation_messages')->insert(['conversation_id'=>$conversationId,'request_record_id'=>$requestRecordId,'role'=>'assistant','content'=>$data['result']['reply'],'content_format'=>'markdown','products_json'=>$this->productsJson($assistantProducts),'sequence'=>++$sequence,'prompt_version'=>$data['result']['prompt_version']?:null,'created_at'=>now()]);
                foreach($modelCalls as $call) DB::table('ai_guide_model_calls')->insert(['conversation_id'=>$conversationId,'request_record_id'=>$requestRecordId,'call_index'=>$call['call_index'],'model'=>$call['model'],'protocol'=>$call['protocol'],'stream'=>$call['stream'],'thinking_enabled'=>$call['thinking_enabled'],'input_tokens'=>$call['input_tokens'],'output_tokens'=>$call['output_tokens'],'cache_read_tokens'=>$call['cache_read_tokens'],'cache_creation_tokens'=>$call['cache_creation_tokens'],'total_tokens'=>$call['total_tokens'],'token_source'=>$call['token_source'],'duration_ms'=>$call['duration_ms'],'finish_reason'=>$call['finish_reason']?:null,'success'=>$call['success'],'created_at'=>$now]);
                foreach((array)($data['result']['tool_calls']??[]) as $call){$result=(array)($call['result']??[]);DB::table('ai_guide_tool_calls')->insert(['conversation_id'=>$conversationId,'request_record_id'=>$requestRecordId,'tool_name'=>$call['name'],'arguments_json'=>json_encode($call['arguments']??[],JSON_UNESCAPED_UNICODE),'result_summary_json'=>$this->resultSummary($result),'success'=>($result['success']??true)!==false,'duration_ms'=>(int)($call['duration_ms']??0),'error_message'=>($result['success']??true)===false?mb_substr((string)($result['message']??'工具调用失败'),0,1000):null,'created_at'=>$now]);}
                $requests=DB::table('ai_guide_conversation_requests')->where('conversation_id',$conversationId);
                DB::table('ai_guide_conversations')->where('id',$conversationId)->update(['client_id'=>$data['client_id']?:($conversation->client_id??null),'status'=>$data['success']?'active':'failed','message_count'=>DB::table('ai_guide_conversation_messages')->where('conversation_id',$conversationId)->count(),'request_count'=>(clone $requests)->count(),'model_call_count'=>DB::table('ai_guide_model_calls')->where('conversation_id',$conversationId)->count(),'tool_call_count'=>DB::table('ai_guide_tool_calls')->where('conversation_id',$conversationId)->count(),'input_tokens'=>(clone $requests)->sum('input_tokens'),'output_tokens'=>(clone $requests)->sum('output_tokens'),'cache_read_tokens'=>(clone $requests)->sum('cache_read_tokens'),'cache_creation_tokens'=>(clone $requests)->sum('cache_creation_tokens'),'total_tokens'=>(clone $requests)->sum('total_tokens'),'first_token_ms'=>$data['first_token_ms']??($conversation->first_token_ms??null),'total_duration_ms'=>(clone $requests)->sum('duration_ms'),'last_message_at'=>now(),'updated_at'=>now()]);
            });
        } catch (\Throwable $e) { report($e); }
    }
    private function title(string $input): string{$input=trim(preg_replace('/\s+/',' ',$input));return mb_strlen($input)>40?mb_substr($input,0,40).'...':($input?:'新会话');}
    private function resultSummary(array $result): string{$summary=['success'=>$result['success']??true,'message'=>$result['message']??null,'total'=>$result['total']??null];if(is_array($result['data']??null))$summary['data_count']=count($result['data']);return json_encode($summary,JSON_UNESCAPED_UNICODE);}
    private function toolProducts(array $calls): array{$items=[];foreach($calls as $call){$result=(array)($call['result']??[]);$items=array_merge($items,(array)($result['data']??[]));}return $this->normalizeProducts($items);}
    private function normalizeProducts(array $items): array{$products=[];foreach($items as $item){if(!is_array($item))continue;$id=trim((string)($item['item_id']??''));$title=trim((string)($item['title']??''));if($id===''||$title==='')continue;$products[]=['item_id'=>$id,'title'=>$title,'image_url'=>(string)($item['image_url']??$item['main_pic']??''),'daily_price'=>(string)($item['daily_price']??'0'),'rent_period_text'=>(string)($item['rent_period_text']??''),'tags'=>$this->normalizeTags($item['tags']??$item['rent_plans']??[]),'detail_url'=>(string)($item['detail_url']??'')];}return $this->mergeProducts($products);}
    private function normalizeTags($value): array{$tags=[];foreach((array)$value as $tag){if(!is_scalar($tag))continue;$tag=trim((string)$tag);if($tag===''||mb_strlen($tag)>24||isset($tags[$tag]))continue;$tags[$tag]=true;if(count($tags)>=4)break;}return array_keys($tags);}
    private function mergeProducts(array ...$groups): array{$merged=[];foreach($groups as $group)foreach($group as $product){$id=(string)($product['item_id']??'');if($id!=='')$merged[$id]=$product;}return array_values($merged);}
    private function productsJson(array $products): ?string{return empty($products)?null:json_encode($products,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
}
