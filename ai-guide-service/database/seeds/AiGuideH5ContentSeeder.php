<?php

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AiGuideH5ContentSeeder extends Seeder
{
    public function run()
    {
        $now=now();
        $ranking='https://h5.jitangcn.com/h5/activity/h5Temp/index?activity_code=xydz07';
        $questions=array_map(function($text,$index){return ['text'=>$text,'enabled'=>true,'sort'=>$index+1];},['预算每天 10 元，推荐适合办公的轻薄本','想租一台拍 vlog 清晰的手机','帮我对比两款平板的租金和租期','短期旅行适合租什么相机','第一次租数码产品需要注意什么'],array_keys(range(1,5)));
        $legacyGuideTags=['商务办公','旅行拍摄','日常通勤','游戏娱乐','学生学习','直播设备','短期出差','家庭娱乐'];
        $guideTags=array_merge($legacyGuideTags,['摄影创作','视频剪辑','线上会议','移动办公','居家学习','户外露营','聚会娱乐','毕业设计','临时备用','新品体验','婚礼拍摄','赛事观影']);
        $banners=[
            ['title'=>'轻薄办公本，按需灵活租','image_url'=>'/banners/laptop-rental.jpg','link_url'=>$ranking,'enabled'=>true],
            ['title'=>'热门手机租赁，低门槛体验','image_url'=>'/banners/phone-rental.jpg','link_url'=>$ranking,'enabled'=>true],
            ['title'=>'旅行影像装备，短租更轻松','image_url'=>'/banners/camera-rental.jpg','link_url'=>$ranking,'enabled'=>true],
        ];
        $existingBanners=DB::table('ai_guide_configs')->where('config_group','h5')->where('config_key','banners')->first();
        $shouldInitializeBanners=!$existingBanners||empty(json_decode($existingBanners->config_value_json,true));
        $this->fillIfEmpty('quick_questions',$questions,$now);
        $questionRow=DB::table('ai_guide_configs')->where('config_group','h5')->where('config_key','quick_questions')->first();
        $storedQuestions=$questionRow?json_decode($questionRow->config_value_json,true):[];
        if($questionRow&&$questionRow->updated_by==='seeder'&&isset($storedQuestions[0])&&!is_array($storedQuestions[0])){DB::table('ai_guide_configs')->where('id',$questionRow->id)->update(['config_value_json'=>json_encode($questions,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'version'=>(int)$questionRow->version+1,'updated_at'=>$now]);}
        $guideRow=DB::table('ai_guide_configs')->where('config_group','h5')->where('config_key','guide_tags')->first();
        $storedGuideTags=$guideRow?json_decode($guideRow->config_value_json,true):[];
        if(!$guideRow||$storedGuideTags===$legacyGuideTags){DB::table('ai_guide_configs')->updateOrInsert(['config_group'=>'h5','config_key'=>'guide_tags'],['config_value_json'=>json_encode($guideTags,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'status'=>'published','version'=>$guideRow?((int)$guideRow->version+1):1,'created_by'=>$guideRow?$guideRow->created_by:'seeder','updated_by'=>'seeder','created_at'=>$guideRow?$guideRow->created_at:$now,'updated_at'=>$now]);}
        $this->fillIfEmpty('banners',$banners,$now);
        $bannerConfig=DB::table('ai_guide_configs')->where('config_group','h5')->where('config_key','banners_enabled')->first();
        if($shouldInitializeBanners&&(!$bannerConfig||json_decode($bannerConfig->config_value_json,true)!==true)){DB::table('ai_guide_configs')->updateOrInsert(['config_group'=>'h5','config_key'=>'banners_enabled'],['config_value_json'=>'true','status'=>'published','version'=>$bannerConfig?((int)$bannerConfig->version+1):1,'created_by'=>$bannerConfig?$bannerConfig->created_by:'seeder','updated_by'=>'seeder','created_at'=>$bannerConfig?$bannerConfig->created_at:$now,'updated_at'=>$now]);}
        Cache::forget(\App\Services\AiGuide\RuntimeConfigService::CACHE_KEY);
    }
    private function fillIfEmpty(string $key,array $value,$now):void
    {
        $row=DB::table('ai_guide_configs')->where('config_group','h5')->where('config_key',$key)->first();
        $current=$row?json_decode($row->config_value_json,true):[];
        if($key==='quick_questions'&&is_array($current)&&count($current)>=5)return;
        if($key==='banners'&&is_array($current)&&count($current)>0)return;
        DB::table('ai_guide_configs')->updateOrInsert(['config_group'=>'h5','config_key'=>$key],['config_value_json'=>json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'status'=>'published','version'=>$row?((int)$row->version+1):1,'created_by'=>$row?$row->created_by:'seeder','updated_by'=>'seeder','created_at'=>$row?$row->created_at:$now,'updated_at'=>$now]);
    }
}
