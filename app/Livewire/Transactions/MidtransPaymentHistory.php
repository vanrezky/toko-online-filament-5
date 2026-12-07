<?php

namespace App\Livewire\Transactions;

use App\Models\Transaction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Component;

class MidtransPaymentHistory extends Component
{
    public Transaction $record;

    public Collection $paymentAttempts;

    public function mount(Transaction $record): void
    {
        Gate::authorize('view', $record);
        abort_unless($record->payment_method === 'midtrans', 404);

        $this->record = $record;
        $this->paymentAttempts = $record->midtransPaymentAttempts()->latest('id')->get();
    }

    public function render(): View
    {
        return view('livewire.transactions.midtrans-payment-history');
    }
}
