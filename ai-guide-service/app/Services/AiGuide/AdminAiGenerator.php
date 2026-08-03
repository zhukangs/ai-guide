<?php

namespace App\Services\AiGuide;

use App\Services\AiGuide\ModelClients\ChatClient;
use App\Services\AiGuide\Tools\ToolRegistry;

class AdminAiGenerator
{
    private $client;private $tools;private $runtime;
    public function __construct(ChatClient $client,ToolRegistry $tools,RuntimeConfigService $runtime){$this->client=$client;$this->tools=$tools;$this->runtime=$runtime;}
    public function generate(string $instruction,string $fallback,int $maxTokens=500):array
    {
        try{$connection=$this->runtime->modelConnection();$this->client->configure($connection['model'],$connection['protocol'],$connection['api_key'],$connection['base_url']);$this->client->setThinkingEnabled(false);$this->client->setMaxTokens($maxTokens);$this->client->setTimeout(10);$result=$this->client->chatWithTools([['role'=>'system','content'=>'你是AI导购后台运营助手。禁止调用工具。严格按照用户要求直接输出结果，不解释生成过程。'],['role'=>'user','content'=>$instruction]],[],false);$content=trim((string)($result['content']??''));if($content==='')throw new \RuntimeException('empty');return ['content'=>$content,'source'=>'ai'];}catch(\Throwable $e){return ['content'=>$fallback,'source'=>'template'];}
    }
}
