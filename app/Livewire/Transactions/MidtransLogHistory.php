<?php

namespace App\Livewire\Transactions;

use App\Filament\Resources\IntegrationLogs\IntegrationLogResource;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Component;

class MidtransLogHistory extends Component
{
    public Transaction $record;

    public Collection $paymentAttempts;

    public Collection $integrationResponses;

    public bool $canViewIntegrationLogs = false;

    public function mount(Transaction $record): void
    {
        Gate::authorize('view', $record);
        abort_unless($record->payment_method === 'midtrans', 404);

        $this->record = $record;
        $this->paymentAttempts = $record->midtransPaymentAttempts()->latest('id')->get();
        $this->canViewIntegrationLogs = IntegrationLogResource::canViewAny();
        $this->integrationResponses = $this->canViewIntegrationLogs
            ? $record->paymentResponses()->where('provider', 'midtrans')->latest()->get()
            : new Collection;
    }

    public function render(): View
    {
        return view('livewire.transactions.midtrans-log-history');
    }
}
