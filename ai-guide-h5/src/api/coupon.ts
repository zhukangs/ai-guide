import { authorizationHeader } from './business'

const API_BASE = import.meta.env.VITE_API_BASE_URL ?? ''

export async function receiveCoupon(activityId: string, couponId: string): Promise<void> {
  const authorization = authorizationHeader()
  const response = await fetch(`${API_BASE}/ai/v1/business/coupons/receive`, {
    method: 'POST',
    headers: {'Content-Type':'application/json',Accept:'application/json',...(authorization?{Authorization:authorization}:{})},
    body: JSON.stringify({activity_id:Number(activityId||0),coupon_id:Number(couponId)}),
  })
  const data=await response.json().catch(()=>null) as {code?:number;message?:string}|null
  if(!response.ok||!data||![0,10000].includes(Number(data.code??0)))throw new Error(data?.message||'优惠券领取失败，请稍后重试')
}
