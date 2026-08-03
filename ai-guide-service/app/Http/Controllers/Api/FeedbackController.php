<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FeedbackController extends Controller
{
    public function store(Request $request)
    {
        $type=(string)$request->input('feedback_type','');$rating=(string)$request->input('rating','');
        $allowed=$type==='service'?['satisfied','unsatisfied']:($type==='message'?['like','dislike']:[]);
        if(!in_array($rating,$allowed,true))return response()->json(['message'=>'评价参数不合法'],422);
        $tags=array_values(array_filter(array_map('strval',(array)$request->input('tags',[]))));
        $id=DB::table('ai_guide_feedback')->insertGetId(['feedback_type'=>$type,'session_id'=>trim((string)$request->input('session_id',''))?:null,'client_id'=>trim((string)$request->input('client_id',''))?:null,'message_ref'=>trim((string)$request->input('message_ref',''))?:null,'rating'=>$rating,'tags_json'=>empty($tags)?null:json_encode(array_slice($tags,0,10),JSON_UNESCAPED_UNICODE),'comment'=>mb_substr(trim((string)$request->input('comment','')),0,1000)?:null,'message_excerpt'=>mb_substr(trim((string)$request->input('message_excerpt','')),0,500)?:null,'created_at'=>now()]);
        return response()->json(['id'=>$id,'submitted'=>true],201);
    }
}

