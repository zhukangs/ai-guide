import fs from "node:fs/promises";
import { Presentation, PresentationFile } from "@oai/artifact-tool";

const OUT = "/Users/zhukang/code/other/ai-guide/output/jitang-ai-competition-native-v1/机汤AI智能导购-比赛汇报.pptx";
const RENDER = "/Users/zhukang/code/other/ai-guide/output/jitang-ai-competition-native-v1/rendered";
const SCREENSHOT = "/Users/zhukang/code/other/ai-guide/images/h5/01.png";
const LOGO = "/Users/zhukang/code/other/ai-guide/output/jitang-ai-competition-native-v1/assets/logo-cropped.png";
const W = 1280, H = 720;
const C = { navy: "#071A2B", navy2: "#0D263B", ink: "#102234", muted: "#597083", pale: "#EEF5F7", white: "#FFFFFF", mint: "#25D5B2", mint2: "#A7F3D0", cyan: "#5CD8FF", line: "#D9E5EA", coral: "#FF846B", amber: "#F7B84B" };

async function bytes(path) { const b = await fs.readFile(path); return b.buffer.slice(b.byteOffset, b.byteOffset + b.byteLength); }
function box(slide, x, y, w, h, fill, radius=18, line="none") {
  return slide.shapes.add({geometry:"roundRect", position:{left:x,top:y,width:w,height:h}, fill, line:{style:"solid",fill:line,width:line==="none"?0:1}, borderRadius:radius});
}
function rect(slide, x, y, w, h, fill) { return slide.shapes.add({geometry:"rect",position:{left:x,top:y,width:w,height:h},fill,line:{style:"solid",fill:"none",width:0}}); }
function txt(slide, text, x, y, w, h, size=20, color=C.ink, bold=false, align="left", font="Microsoft YaHei") {
  const s=slide.shapes.add({geometry:"textbox",position:{left:x,top:y,width:w,height:h},fill:"none",line:{style:"solid",fill:"none",width:0}});
  s.text=text; s.text.style={fontSize:size,color,bold,alignment:align,fontFamily:font,verticalAlignment:"middle",wrap:true}; return s;
}
function line(slide,x,y,w,color=C.line,h=2){return rect(slide,x,y,w,h,color);}
function title(slide, num, section, headline, dark=false) {
  txt(slide, `${String(num).padStart(2,"0")}  /  ${section}`, 64, 38, 430, 28, 14, dark?C.mint:C.muted, true);
  txt(slide, headline, 64, 76, 1120, 66, 38, dark?C.white:C.ink, true);
  line(slide,64,150,1152,dark?"#294358":C.line,2);
}
function footer(slide,n,dark=false){txt(slide,"机汤科技 · 机汤AI智能导购",64,681,420,20,11,dark?"#7893A5":"#8AA0AE",false);txt(slide,String(n).padStart(2,"0"),1160,681,56,20,12,dark?C.mint:C.muted,true,"right");}
function bullet(slide, x,y,w, head, body, accent=C.mint, dark=false, idx=null){
  if(idx!==null){txt(slide,String(idx).padStart(2,"0"),x,y,42,30,15,accent,true);}
  rect(slide,x+(idx!==null?48:0),y+8,8,8,accent);
  const ox=x+(idx!==null?68:20);
  txt(slide,head,ox,y-2,w-(ox-x),30,21,dark?C.white:C.ink,true);
  txt(slide,body,ox,y+32,w-(ox-x),58,16,dark?"#B9CBD6":C.muted,false);
}
function notes(slide, text){slide.speakerNotes.textFrame.setText(`${text}\n\n[Sources]\n- 用户提供的《机汤AI-比赛文档-新维度版.md》与确认内容。`);}

const p=Presentation.create({slideSize:{width:W,height:H}});

// 1 Cover
{
 const s=p.slides.add(); s.background.fill=C.navy;
 rect(s,0,0,18,H,C.mint); rect(s,880,0,400,H,C.navy2);
 const logo=await bytes(LOGO); s.images.add({blob:logo,contentType:"image/png",alt:"机汤科技 Logo",fit:"contain",position:{left:64,top:34,width:265,height:106}});
 txt(s,"机汤AI",72,145,560,90,62,C.white,true);
 txt(s,"智能导购",72,226,560,90,62,C.white,true);
 txt(s,"3C 数码租赁场景下的业务型 AI Agent",76,340,610,42,24,"#BFD0DA",false);
 line(s,76,410,110,C.mint,5);
 txt(s,"让复杂的租赁决策变得\n简单、可信、可执行",76,438,580,104,30,C.white,true);
 txt(s,"AI · TOOL USE · REAL BUSINESS",916,92,260,24,12,C.mint,true,"right");
 txt(s,"01",930,190,220,110,82,"#24445A",true,"right");
 txt(s,"公司  机汤科技\n汇报人  朱康\n部门  研发部－后端组\n赛道  技术类",930,396,240,154,17,C.white,false);
 txt(s,"AI INNOVATION COMPETITION",930,620,240,24,12,"#7893A5",true);
 notes(s,"大家好，我是机汤科技研发部后端组的朱康。今天汇报的项目是机汤AI智能导购。它面向3C数码租赁场景，希望利用大模型和真实业务数据，帮助用户更简单、更可信地完成租赁决策。");
}

// 2 Agenda
{
 const s=p.slides.add(); s.background.fill=C.white; title(s,2,"目录","从业务问题，到真实链路验证");
 const items=[
  ["01","为什么做","行业背景与用户痛点","WHY"],
  ["02","产品是什么","业务Agent与功能体验","PRODUCT"],
  ["03","如何实现","工具调用、数据增强与架构","ENGINEERING"],
  ["04","现场验证","一条真实需求跑完整闭环","DEMO"]
 ];
 items.forEach((it,i)=>{const y=190+i*104; txt(s,it[0],72,y,70,54,32,i===3?C.coral:C.mint,true); txt(s,it[1],160,y,250,44,26,C.ink,true); txt(s,it[2],430,y,530,44,18,C.muted,false); txt(s,it[3],1030,y,170,44,13,C.muted,true,"right"); line(s,160,y+70,1040,C.line,1);});
 txt(s,"核心问题",72,622,100,24,14,C.muted,true); txt(s,"AI 能否从“会聊天”走进真实租赁决策？",180,608,900,44,24,C.ink,true);
 footer(s,2); notes(s,"接下来我会从四个方面介绍。首先说明我们为什么选择租赁导购这个场景；然后介绍产品和功能；第三部分重点讲实现思路与技术架构；最后通过现场演示验证完整业务链路。");
}

// 3 Background
{
 const s=p.slides.add(); s.background.fill=C.pale; title(s,3,"项目背景","租赁不是简单搜索，而是一项高门槛决策");
 const items=[
  ["商品非标","同款商品存在全新、99新、95新等不同成色","成色"],
  ["方案复杂","短租、月租、长租、续租、买断等方案并存","租期"],
  ["费用分散","租金、押金、保险费、买断价需要自行拼接","费用"],
  ["信任更高","信用授权与长期履约让用户更加谨慎","信任"]
 ];
 items.forEach((it,i)=>{const x=64+(i%2)*584,y=188+Math.floor(i/2)*154; box(s,x,y,552,126,C.white,18,C.line); txt(s,it[2],x+24,y+18,68,24,13,C.mint,true); txt(s,it[0],x+24,y+48,180,32,23,C.ink,true); txt(s,it[1],x+210,y+32,310,64,16,C.muted,false);});
 box(s,64,520,1152,108,C.navy,20); txt(s,"用户缺少的不是商品",92,542,440,38,27,C.white,true); txt(s,"而是一个能够帮助他整理信息、算清成本并完成选择的顾问。",540,534,626,58,20,C.mint2,true);
 footer(s,3); notes(s,"我们首先观察到，租赁和普通电商购买存在明显区别。同一款商品可能有不同成色、不同租期和不同到期方案。用户除了看商品参数，还要理解日租金、每期租金、保险费、押金和买断价。信息虽然都存在，但分散在不同页面，因此用户真正缺少的并不是更多商品，而是帮助他把信息整理清楚并完成选择的顾问。");
}

// 4 Pain
{
 const s=p.slides.add(); s.background.fill=C.white; title(s,4,"用户痛点","传统搜索只能找到商品，无法帮助用户做决定");
 const data=[
  ["需求难匹配","“想租一台拍 vlog 清晰的手机”","传统搜索只识别到“手机”"],
  ["商品难比较","参数、价格、成色和租期分散","用户反复切换页面"],
  ["租金难算清","日租价不等于最终支出","完整租赁成本难理解"],
  ["服务太被动","复合问题依赖人工客服","受时间与人力限制"]
 ];
 data.forEach((d,i)=>{const y=186+i*92; txt(s,String(i+1).padStart(2,"0"),72,y,54,46,27,i===3?C.coral:C.mint,true); txt(s,d[0],142,y,230,36,22,C.ink,true); txt(s,d[1],382,y,415,42,17,C.muted,false); txt(s,"→",820,y,44,34,24,C.line,true,"center"); txt(s,d[2],880,y,318,42,18,C.ink,true); line(s,142,y+60,1056,C.line,1);});
 box(s,64,578,1152,68,C.pale,12); txt(s,"搜索解决“有什么”",90,592,330,36,22,C.muted,true); txt(s,"导购需要解决“为什么选”和“应该选哪个”",430,590,735,38,24,C.ink,true);
 footer(s,4); notes(s,"这些行业特征最终形成四个核心痛点。第一是自然语言需求难以被传统搜索理解；第二是用户需要自己完成跨商品比较；第三是租金规则复杂，很难快速算清；第四是复杂问题高度依赖人工客服。因此传统搜索只能告诉用户有什么商品，但不能回答用户为什么选，以及到底应该选哪个。");
}

// 5 Project intro
{
 const s=p.slides.add(); s.background.fill=C.navy; title(s,5,"项目介绍","机汤AI不是陪聊机器人，而是业务型 AI Agent",true);
 txt(s,"理解需求，调用真实业务接口，生成可比较、可试算、可下单的导购建议。",64,170,1120,54,25,C.white,true);
 const steps=["自然语言需求","识别场景条件","调用业务工具","补齐租赁数据","生成导购建议","商品卡与入口"];
 steps.forEach((v,i)=>{const x=64+i*188; if(i<5){rect(s,x+148,310,40,2,"#376078"); txt(s,"›",x+160,289,24,40,24,C.mint,true,"center");} box(s,x,260,150,112,i===5?C.mint:C.navy2,16,"#31516A"); txt(s,String(i+1).padStart(2,"0"),x+16,274,40,24,13,i===5?C.navy:C.mint,true); txt(s,v,x+16,310,118,42,17,i===5?C.navy:C.white,true,"center");});
 const ends=[["H5 用户端","面向租赁用户"],["AI 服务端","模型与工具编排"],["Admin 后台","运营与管理"]];
 ends.forEach((d,i)=>{const x=64+i*388; line(s,x,438,330,i===1?C.mint:C.cyan,4); txt(s,d[0],x,460,330,34,23,C.white,true); txt(s,d[1],x,500,330,30,16,"#9FB5C3",false);});
 txt(s,"完整闭环：前台可用 · 中台可控 · 后台可运营",64,600,1080,36,21,C.mint2,true);
 footer(s,5,true); notes(s,"基于这些问题，我们开发了机汤AI智能导购。它不是一个只负责聊天的机器人，而是部署在真实业务链路上的AI Agent。用户可以直接描述用途、预算和租期，AI会判断需要调用什么工具，从公司商品接口获取真实数据，补齐价格和租赁信息，最后生成推荐、对比或试算结果，并提供可以继续操作的商品入口。");
}

// 6 Product
{
 const s=p.slides.add(); s.background.fill=C.white; title(s,6,"产品功能","对话降低门槛，商品卡把建议连接到业务入口");
 const img=await bytes(SCREENSHOT); box(s,720,180,496,430,C.pale,22,C.line); s.images.add({blob:img,contentType:"image/png",alt:"机汤AI H5首页截图",fit:"contain",position:{left:742,top:198,width:452,height:392},geometry:"roundRect",borderRadius:16});
 const funcs=[
  ["商品推荐","按品类、用途、预算与租期推荐，最多3款"],
  ["商品咨询","基于真实配置、租期与价格回答"],
  ["商品对比","结构化比较差异、适用人群与选择建议"],
  ["租金试算","按每期租金和期数计算真实总租金"],
  ["优惠推荐","结合商品与场景推荐真实可用优惠券"],
  ["订单咨询","读取真实订单并解释状态与费用"]
 ];
 funcs.forEach((d,i)=>{const y=177+i*68; txt(s,String(i+1).padStart(2,"0"),66,y,44,30,14,C.mint,true); txt(s,d[0],116,y,150,30,19,C.ink,true); txt(s,d[1],270,y,410,42,15,C.muted,false);});
 box(s,64,598,620,48,C.navy,12); txt(s,"补充：猜你喜欢 · 商品榜单 · 会话历史 · 思考过程 · 用户反馈 · 运营后台",84,605,580,30,14,C.white,true);
 footer(s,6); notes(s,"用户侧采用对话式交互，同时保留快捷入口降低使用门槛。目前已经覆盖商品推荐、咨询、对比、租金试算、优惠推荐和订单咨询等核心场景。页面上既可以直接输入自然语言，也可以通过推荐问题、场景标签和底部快捷入口快速触发。AI回复不仅包含文字，还能够渲染真实商品卡片和操作入口。");
}

// 7 Value
{
 const s=p.slides.add(); s.background.fill=C.pale; title(s,7,"业务价值","当前先验证业务闭环，后续再验证增长数据");
 const vals=[
  ["用户","降低规则理解成本","减少跨页搜索比较","把费用解释变成建议"],
  ["业务","缩短需求到商品入口","承接更多复杂需求","提供全天候顾问服务"],
  ["运营","沉淀真实用户需求","模型与提示词在线配置","反馈和工具调用可追踪"],
  ["技术","验证真实Tool-Use","沉淀可复用编排能力","支撑客服、选品与营销"]
 ];
 vals.forEach((d,i)=>{const x=64+i*288; line(s,x,180,238,i===0?C.mint:i===1?C.cyan:i===2?C.amber:C.coral,5); txt(s,d[0]+"价值",x,206,238,36,24,C.ink,true); for(let j=1;j<4;j++){rect(s,x,266+(j-1)*66,7,7,C.mint);txt(s,d[j],x+20,250+(j-1)*66,218,48,16,C.muted,j===1);}});
 box(s,64,504,1152,122,C.white,18,C.line); txt(s,"DEMO 阶段",88,526,190,30,19,C.coral,true); txt(s,"现在验证",300,522,160,34,21,C.ink,true); txt(s,"需求理解 · 真实检索 · 推荐/试算 · 业务入口",455,522,700,34,19,C.muted,false); line(s,300,566,855,C.line,1); txt(s,"上线后度量",300,578,160,30,18,C.ink,true); txt(s,"首字响应 · 工具成功率 · 商品卡点击 · 继续咨询 · 转人工比例",455,576,700,34,17,C.muted,false);
 footer(s,7); notes(s,"由于项目目前处于Demo验证阶段，我们没有使用未经验证的增长数字。这一阶段重点验证的是，AI能否真正理解用户需求、能否获取真实商品、能否完成推荐和试算，以及能否将结果转化为业务入口。只要这条链路成立，后续才有条件进一步验证转化率、咨询承接率和用户决策效率。");
}

// 8 Process
{
 const s=p.slides.add(); s.background.fill=C.white; title(s,8,"实现思路","大模型负责理解与表达，工具负责真实与准确");
 const steps=[
  ["理解需求","品类 / 场景 / 预算 / 租期"],["工具调用","模型决策并查询真实业务"],["数据增强","补齐租金 / 成色 / 买断"],["结果生成","真实上下文 + 商品标记"],["流式交付","正文 / 进度 / 商品卡入口"]
 ];
 steps.forEach((d,i)=>{const x=64+i*230; if(i<4){rect(s,x+190,283,40,2,C.line);txt(s,"›",x+202,266,24,34,20,C.mint,true,"center");} txt(s,String(i+1),x,218,44,26,13,C.mint,true); box(s,x,250,190,104,i===4?C.navy:C.pale,14,i===4?C.navy:C.line); txt(s,d[0],x+16,264,158,28,19,i===4?C.white:C.ink,true,"center"); txt(s,d[1],x+16,300,158,38,13,i===4?C.mint2:C.muted,false,"center");});
 txt(s,"可靠性机制",64,398,250,34,24,C.ink,true);
 const safe=[
  ["防循环","工具调用轮次设上限，末轮强制输出正文"],
  ["防幻觉","商品、价格和库存只允许来自真实业务接口"],
  ["防丢卡","商品标记协议 + 后端兜底，确保入口稳定渲染"]
 ];
 safe.forEach((d,i)=>{const x=64+i*386; box(s,x,454,354,126,C.white,16,C.line); rect(s,x,454,8,126,i===0?C.coral:i===1?C.mint:C.cyan); txt(s,d[0],x+26,472,120,30,20,C.ink,true); txt(s,d[1],x+26,510,300,50,15,C.muted,false);});
 footer(s,8); notes(s,"在实现上，我们把大模型和业务工具进行了明确分工。模型擅长理解用户意图和组织表达，但不直接生成商品事实。当它需要商品信息时，必须调用真实业务工具。工具返回数据后，数据增强层继续补齐租金、成色和买断价，再把完整结果交给模型。因此，大模型负责理解和表达，业务工具负责真实和准确。");
}

// 9 One model
{
 const s=p.slides.add(); s.background.fill=C.navy; title(s,9,"核心技术设计","One-Model + Tool-Use：上下文更连贯，编排更简单",true);
 txt(s,"传统多 Agent",72,180,470,42,26,"#AFC2CE",true); txt(s,"机汤AI",718,180,470,42,26,C.mint,true);
 const left=["意图识别 Agent","商品推荐 Agent","话术生成 Agent","多次调用，延迟累积","跨 Agent 上下文易丢失"];
 left.forEach((v,i)=>{txt(s,"—",76,244+i*56,30,30,18,"#5E7A8C",true);txt(s,v,112,240+i*56,410,38,18,"#B8CBD6",false);});
 line(s,628,188,2,"#31516A",376);
 const right=["统一模型理解完整对话","按需调用不同业务工具","新增能力只需注册 Tool","单一上下文保持一致","末轮强制正文，避免死循环"];
 right.forEach((v,i)=>{txt(s,"✓",720,244+i*56,30,30,18,C.mint,true);txt(s,v,758,240+i*56,430,38,18,C.white,i===0);});
 box(s,718,548,470,64,"#102F45",12,"#31516A"); txt(s,"双协议适配 · 多模型配置 · 连接测试 · 在线热更新",738,560,430,40,16,C.mint2,true,"center");
 footer(s,9,true); notes(s,"在模型编排上，我们没有采用多个Agent串行处理，而是使用一个统一模型完成意图理解、工具选择和回复生成。这样可以避免多次模型调用导致的延迟，也减少Agent之间的上下文丢失。新增业务能力时，只需要注册新的工具，不需要重写整套编排流程。");
}

// 10 Architecture
{
 const s=p.slides.add(); s.background.fill=C.pale; title(s,10,"技术架构","三端一芯，连接模型能力与真实业务系统");
 txt(s,"主数据流  用户输入 → 模型决策 → 工具调用 → 数据增强 → SSE 返回",64,158,1152,18,12,C.mint,true,"right");
 const layers=[
  ["用户与运营层",C.white,["H5 对话端","Admin 管理后台"]],
  ["AI 服务层",C.navy,["对话编排","模型协议适配","工具注册中心","商品数据增强","配置中心","流式输出"]],
  ["外部能力层",C.white,["大模型 API","商品搜索 API","商品详情 API","优惠券 / 订单 API"]],
  ["数据层",C.white,["MySQL：配置 / 统计 / 审计","Redis：会话 / 缓存 / 数据增强缓存"]]
 ];
 const ys=[186,286,430,548], hs=[72,116,88,76];
 layers.forEach((l,i)=>{txt(s,l[0],64,ys[i]+12,150,42,17,i===1?C.mint:C.muted,true); box(s,230,ys[i],986,hs[i],l[1],14,i===1?C.navy:C.line); const gap=(946/l[2].length); l[2].forEach((v,j)=>{if(j>0) rect(s,250+j*gap,ys[i]+18,1,hs[i]-36,i===1?"#31516A":C.line); txt(s,v,254+j*gap,ys[i]+10,gap-12,hs[i]-20,i===1?16:17,i===1?C.white:C.ink,true,"center");}); if(i<3){txt(s,"↓",676,ys[i]+hs[i]+4,30,24,18,C.mint,true,"center");}});
 footer(s,10); notes(s,"整体架构可以概括为三端一芯。用户通过H5发起对话，运营人员通过后台管理模型、提示词和运行配置，中间的AI服务负责模型调用、工具编排、数据增强和流式输出。底层连接大模型服务与公司现有商品、优惠券和订单接口，MySQL负责持久化，Redis负责会话和缓存。");
}

// 11 Demo
{
 const s=p.slides.add(); s.background.fill=C.navy;
 txt(s,"11  /  现场验证",64,42,330,26,14,C.mint,true); txt(s,"LIVE",64,120,600,104,82,C.white,true); txt(s,"DEMO",64,210,600,104,82,C.mint,true);
 box(s,690,92,526,132,"#102F45",20,"#31516A"); txt(s,"演示问题",716,108,130,28,15,C.mint,true); txt(s,"想租一台拍 vlog 清晰、\n适合旅行携带的手机",716,142,470,66,24,C.white,true);
 const route=["输入真实场景需求","观察需求分析与进度","返回不超过3款真实商品","确认每款商品卡与入口","追问性价比并保持上下文","发起对比或租金试算","后台查看调用与耗时"];
 route.forEach((v,i)=>{const y=350+i*42; txt(s,String(i+1).padStart(2,"0"),68,y,42,26,13,C.mint,true); txt(s,v,122,y-2,488,30,17,C.white,i===0); if(i<6) line(s,84,y+27,2,"#31516A",16);});
 txt(s,"观察重点",690,286,150,32,22,C.white,true); const obs=[["01","理解自然语言场景"],["02","只使用真实商品数据"],["03","结果可以继续操作"]]; obs.forEach((d,i)=>{box(s,690,340+i*86,526,66,i===2?C.mint:"#102F45",14,i===2?C.mint:"#31516A");txt(s,d[0],710,352+i*86,44,36,15,i===2?C.navy:C.mint,true);txt(s,d[1],766,350+i*86,420,40,19,i===2?C.navy:C.white,true);});
 footer(s,11,true); notes(s,"接下来我通过一个真实问题演示完整链路。这里我不输入标准商品名称，而是直接描述使用场景，看看系统能否理解需求、调用真实商品接口、给出推荐，并在继续追问时保持上下文。演示时依次检查推荐数量、商品卡片、上下文追问、对比或试算以及后台调用记录。");
}

// 12 Close
{
 const s=p.slides.add(); s.background.fill=C.navy; rect(s,0,0,W,14,C.mint);
 txt(s,"THANK YOU",64,72,1120,66,24,C.mint,true);
 txt(s,"AI 不只是回答问题",64,176,1100,70,48,C.white,true);
 txt(s,"更应该进入业务，帮助用户完成一件事。",64,250,1100,78,42,C.white,true);
 line(s,64,374,120,C.mint,6);
 txt(s,"机汤AI已经跑通：自然语言需求 → 真实工具调用 → 数据增强 → 结构化结果 → 运营追踪",64,416,1120,58,21,"#BFD0DA",false);
 txt(s,"Q&A",64,534,420,92,66,C.mint,true);
 txt(s,"朱康  ·  研发部－后端组  ·  技术类",726,550,490,32,17,C.white,true,"right");
 const logo=await bytes(LOGO); s.images.add({blob:logo,contentType:"image/png",alt:"机汤科技 Logo",fit:"contain",position:{left:936,top:588,width:280,height:96}});
notes(s,"机汤AI目前仍处于验证阶段，但它已经跑通了从自然语言需求、真实工具调用，到结构化结果和运营追踪的完整链路。我们希望验证的不是AI能不能聊天，而是AI能不能真正进入业务、帮助用户完成一件事情。我的汇报结束，感谢各位评委，欢迎提问。");
}

// 13 Appendix: reliability
{
 const s=p.slides.add(); s.background.fill=C.white; title(s,13,"答辩附录","工具失败、超时或循环调用时，系统如何兜底");
 txt(s,"A",64,176,160,126,92,C.mint,true); txt(s,"可靠性不是一句“重试”，而是一组有边界的保护机制。",232,184,920,58,25,C.ink,true);
 const rows=[
  ["调用上限","工具循环最多 6 轮；最后一轮禁用工具并强制生成正文"],
  ["失败重试","仅对超时、网络抖动等可恢复错误重试；参数错误不盲目重试"],
  ["降级回答","工具无数据时明确说明未找到，不允许模型编造商品、价格或库存"],
  ["链路可观测","记录模型轮次、工具参数、耗时、状态和错误，方便后台定位"],
  ["卡片兜底","结构化商品标记与后端补标共同保证商品入口稳定出现"]
 ];
 rows.forEach((d,i)=>{const y=286+i*62; txt(s,String(i+1).padStart(2,"0"),236,y,44,30,13,C.mint,true); txt(s,d[0],290,y-2,150,32,19,C.ink,true); txt(s,d[1],452,y-2,716,40,16,C.muted,false); line(s,290,y+44,878,C.line,1);});
 footer(s,13); notes(s,"如果评委询问工具调用死循环或失败策略，可以从调用上限、可恢复错误重试、无数据降级、调用可观测和商品卡兜底五方面回答。重点是所有重试都有边界，且事实类数据绝不由模型补写。\n\n[Sources]\n- 用户提供的项目文档中关于 Tool-Use 循环、最多 6 轮、末轮禁用工具、工具记录和商品补标的说明。");
}

// 14 Appendix: context and cost
{
 const s=p.slides.add(); s.background.fill=C.pale; title(s,14,"答辩附录","上下文和 Token 成本，需要同时控制“长度”与“价值”");
 txt(s,"B",64,178,150,118,90,C.cyan,true);
 const cols=[
  ["上下文截断","保留系统提示词与最近有效轮次","按 user / assistant / tool 完整配对截断","清理孤立 tool 消息，避免模型 API 400"],
  ["Token 优化","减少重复系统提示与无效历史","工具结果只保留决策所需字段","缓存商品增强结果，避免重复查询与重复输入"],
  ["运营控制","统计每次模型输入、输出与耗时","按场景设置最大输出 Token","从高消耗会话反向优化提示词和工具返回"]
 ];
 cols.forEach((d,i)=>{const x=236+i*318; line(s,x,190,270,i===0?C.cyan:i===1?C.mint:C.amber,5); txt(s,d[0],x,216,270,38,23,C.ink,true); for(let j=1;j<4;j++){rect(s,x,280+(j-1)*78,7,7,C.mint);txt(s,d[j],x+20,262+(j-1)*78,250,58,15,C.muted,j===1);}});
 box(s,236,524,906,86,C.navy,16); txt(s,"原则",260,540,80,28,15,C.mint,true); txt(s,"不是简单删历史，而是优先保留会影响当前决策的上下文。",350,536,760,40,21,C.white,true);
 footer(s,14); notes(s,"如果评委询问多轮上下文和成本，先说明截断必须保证消息配对完整，再说明通过字段裁剪、缓存、输出上限和后台统计控制 Token。核心原则不是机械保留全部历史，而是保留会影响当前任务的有效上下文。\n\n[Sources]\n- 用户提供的项目文档中关于历史配对自愈、30 条会话上限、Token 统计和 Redis 缓存的说明。");
}

// 15 Appendix: RAG
{
 const s=p.slides.add(); s.background.fill=C.navy; title(s,15,"答辩附录","RAG适合解释规则，但不能替代实时业务工具",true);
 txt(s,"C",64,174,160,126,92,C.mint,true);
 txt(s,"当前核心链路",238,184,320,38,24,C.white,true); txt(s,"业务 Tool",238,232,320,62,42,C.mint,true); txt(s,"商品、价格、库存、优惠券、订单都是实时结构化数据，必须查询真实接口。",238,306,390,92,17,"#B9CBD6",false);
 line(s,660,180,2,"#31516A",360);
 txt(s,"适合引入 RAG 的内容",704,184,430,38,24,C.white,true);
 const rag=["租赁规则、免押说明与保险条款","续租、归还、买断等流程说明","客服知识库与内部操作手册","政策版本变化后的可追溯引用"];
 rag.forEach((v,i)=>{txt(s,"✓",706,248+i*62,30,30,18,C.mint,true);txt(s,v,744,244+i*62,420,40,17,C.white,i===0);});
 box(s,238,524,926,78,"#102F45",14,"#31516A"); txt(s,"最佳组合",262,540,120,30,15,C.mint,true); txt(s,"LLM 负责理解与表达  +  Tool 获取实时事实  +  RAG 检索非结构化规则",390,536,740,40,19,C.white,true);
 footer(s,15,true); notes(s,"如果评委问是否适合使用 RAG，可以回答：适合，但不应该用于替代商品和价格工具。实时结构化数据仍由 Tool 获取；RAG 更适合租赁条款、保险规则、售后流程和内部知识库。未来采用 LLM + Tool + RAG 的混合架构。\n\n[Sources]\n- 基于用户提供的项目业务边界与实时商品数据要求形成的架构判断。");
}

await fs.mkdir(RENDER,{recursive:true});
for (const [i,s] of p.slides.items.entries()) {
  const png=await p.export({slide:s,format:"png",scale:1});
  await fs.writeFile(`${RENDER}/slide-${String(i+1).padStart(2,"0")}.png`,new Uint8Array(await png.arrayBuffer()));
  const layout=await s.export({format:"layout"});
  await fs.writeFile(`${RENDER}/slide-${String(i+1).padStart(2,"0")}.layout.json`,await layout.text());
}
const montage=await p.export({format:"webp",montage:true,scale:1});
await fs.writeFile(`${RENDER}/montage.webp`,new Uint8Array(await montage.arrayBuffer()));
const pptx=await PresentationFile.exportPptx(p); await pptx.save(OUT);
console.log(OUT);
