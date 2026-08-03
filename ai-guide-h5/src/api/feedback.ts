const API_BASE = import.meta.env.VITE_API_BASE_URL ?? ''
export async function submitFeedback(payload:{feedback_type:'service'|'message';session_id?:string;client_id:string;message_ref?:string;rating:string;tags?:string[];comment?:string;message_excerpt?:string}){
  const response=await fetch(`${API_BASE}/ai/v1/feedback`,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify(payload)})
  if(!response.ok)throw new Error('评价提交失败')
  return response.json()
}
