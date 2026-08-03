<script setup lang="ts">
import { computed } from 'vue'
import { ImageOff } from 'lucide-vue-next'
import { marked } from 'marked'
import DOMPurify from 'dompurify'

type Product = { item_id:string|number; title:string; image_url?:string; daily_price?:string; tags?:string[] }
type Segment = { key:string; type:'markdown'; content:string } | { key:string; type:'product'; product:Product }
const props=defineProps<{content:string;contentFormat:string;role:string;products?:Product[]}>()
const productMap=computed(()=>new Map((props.products??[]).map(item=>[String(item.item_id),item])))
const segments=computed<Segment[]>(()=>{
  if(props.contentFormat!=='markdown')return[]
  const output:Segment[]=[],marker=/\[\[PRODUCT:([^\]\r\n]+)\]\]/g,rendered=new Set<string>()
  let cursor=0,match:RegExpExecArray|null
  while((match=marker.exec(props.content))!==null){
    const text=props.content.slice(cursor,match.index).trim()
    if(text)output.push({key:`markdown-${output.length}`,type:'markdown',content:text})
    const id=match[1].trim(),product=productMap.value.get(id)
    if(product&&!rendered.has(id)){output.push({key:`product-${id}`,type:'product',product});rendered.add(id)}
    cursor=match.index+match[0].length
  }
  const remaining=props.content.slice(cursor).trim()
  if(remaining)output.push({key:`markdown-${output.length}`,type:'markdown',content:remaining})
  return output
})
function markdown(content:string){const clean=content.replace(/^\s*\*{1,3}\s*$/gm,'').replace(/\n{3,}/g,'\n\n');return DOMPurify.sanitize(marked.parse(clean,{breaks:true}) as string)}
</script>

<template>
  <div class="message-content" :class="{'markdown-preview':contentFormat==='markdown'}">
    <template v-if="contentFormat==='markdown'">
      <template v-for="segment in segments" :key="segment.key">
        <div v-if="segment.type==='markdown'" class="conversation-markdown" v-html="markdown(segment.content)"></div>
        <article v-else class="conversation-product-card">
          <img v-if="segment.product.image_url" :src="segment.product.image_url" alt="">
          <span v-else class="conversation-product-image"><ImageOff :size="18"/></span>
          <span class="conversation-product-main"><strong>{{segment.product.title}}</strong><span class="conversation-product-tags"><i v-for="tag in (segment.product.tags??[]).slice(0,3)" :key="tag">{{tag}}</i></span><b v-if="segment.product.daily_price&&segment.product.daily_price!=='0'">¥{{segment.product.daily_price}}<small>/天</small></b></span>
        </article>
      </template>
    </template>
    <template v-else>
      <div class="conversation-plain">{{content}}</div>
      <div v-if="role==='user'&&products?.length" class="conversation-selected-products">
        <article v-for="product in products" :key="product.item_id" class="conversation-product-card compact">
          <img v-if="product.image_url" :src="product.image_url" alt="">
          <span v-else class="conversation-product-image"><ImageOff :size="16"/></span>
          <span class="conversation-product-main"><strong>{{product.title}}</strong><b v-if="product.daily_price&&product.daily_price!=='0'">¥{{product.daily_price}}<small>/天</small></b></span>
        </article>
      </div>
    </template>
  </div>
</template>
