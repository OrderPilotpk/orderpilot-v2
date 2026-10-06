import { apiClient } from './http';
export type KitchenStation = { id:string; name:string; pairedAt?:string|null; lastSeenAt?:string|null; revokedAt?:string|null; pairingExpiresAt?:string|null };
type R<T>={data:T};
export const kitchenStationsApi={list:async()=>((await apiClient<R<KitchenStation[]>>('/kitchen-stations')).data??[]),create:async(name:string)=>(await apiClient<R<KitchenStation>>('/kitchen-stations',{method:'POST',body:JSON.stringify({name})})).data,pair:async(id:string)=>(await apiClient<R<{station:KitchenStation;pairingCode:string}>>(`/kitchen-stations/${id}/pairing-code`,{method:'POST'})).data,revoke:async(id:string)=>(await apiClient<R<KitchenStation>>(`/kitchen-stations/${id}/revoke`,{method:'POST'})).data};
