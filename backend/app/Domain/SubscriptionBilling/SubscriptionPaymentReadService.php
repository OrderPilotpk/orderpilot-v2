<?php

namespace App\Domain\SubscriptionBilling;

use App\Models\Business;
use App\Models\SubscriptionPayment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class SubscriptionPaymentReadService
{
    public function tenantPayments(Business $business, array $filters = []): LengthAwarePaginator { return $this->page(SubscriptionPayment::query()->with(['allocations.invoice','proof'])->where('business_id',$business->id), $filters, false); }
    public function tenantPayment(Business $business,string $id): array { return $this->row(SubscriptionPayment::query()->with(['allocations.invoice','proof'])->where('business_id',$business->id)->findOrFail($id),false,true); }
    public function adminPayments(array $filters = []): LengthAwarePaginator
    {
        $query = SubscriptionPayment::query()->with(['business', 'allocations.invoice', 'proof']);
        $query->where('status', $filters['status'] ?? SubscriptionPayment::STATUS_PENDING);
        if (! empty($filters['business_id'])) $query->where('business_id', $filters['business_id']);
        if (! empty($filters['payment_method'])) $query->where('payment_method', $filters['payment_method']);
        if (! empty($filters['submitted_from'])) $query->where('submitted_at', '>=', $filters['submitted_from']);
        if (! empty($filters['submitted_to'])) $query->where('submitted_at', '<=', $filters['submitted_to']);
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(fn ($nested) => $nested->where('external_reference', 'like', "%{$search}%")->orWhereHas('business', fn ($business) => $business->where('name', 'like', "%{$search}%")));
        }
        $page = $query->orderBy('submitted_at')->orderBy('id')->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 20))));
        $page->setCollection($page->getCollection()->map(fn ($payment) => $this->row($payment, true)));

        return $page;
    }
    public function adminPayment(string $id): array { return $this->row(SubscriptionPayment::query()->with(['business','allocations.invoice','proof'])->findOrFail($id),true,true); }
    private function page($query,array $filters,bool $admin): LengthAwarePaginator { if(!empty($filters['status']))$query->where('status',$filters['status']); $page=$query->orderByDesc('submitted_at')->paginate(min(100,max(1,(int)($filters['per_page']??20)))); $page->setCollection($page->getCollection()->map(fn($payment)=>$this->row($payment,$admin))); return $page; }
    private function row(SubscriptionPayment $payment,bool $business,bool $proof=false): array { $row=['id'=>$payment->id,'amount_minor'=>(int)$payment->amount_minor,'currency'=>$payment->currency,'payment_method'=>$payment->payment_method,'external_reference'=>$payment->external_reference,'status'=>$payment->status,'submitted_at'=>$payment->submitted_at?->toIso8601String(),'verified_at'=>$payment->verified_at?->toIso8601String(),'rejected_at'=>$payment->rejected_at?->toIso8601String(),'rejection_reason'=>$payment->rejection_reason,'reversed_at'=>$payment->reversed_at?->toIso8601String(),'reversal_reason'=>$payment->reversal_reason,'has_proof'=>$payment->proof!==null,'allocations'=>$payment->allocations->map(fn($a)=>['invoice_id'=>$a->subscription_invoice_id,'amount_minor'=>(int)$a->amount_minor])->values()]; if($business)$row['business']=['id'=>$payment->business?->id,'name'=>$payment->business?->name]; if($proof)$row['proof']=$payment->proof?['id'=>$payment->proof->id,'mime_type'=>$payment->proof->mime_type,'file_size_bytes'=>$payment->proof->file_size_bytes,'original_name'=>$payment->proof->original_name]:null; return $row; }
}
