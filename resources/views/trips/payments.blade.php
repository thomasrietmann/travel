<section id="payments" tabindex="-1" class="surface p-5">
    <h2 class="text-lg font-semibold">Zahlungen</h2>
    <div class="mt-4 grid gap-4 md:grid-cols-3">
        <div>
            <p class="text-sm text-slate-500">Aktive Buchungen · Total</p>
            <p class="mt-1 font-semibold">{{ number_format($trip->total_amount_chf, 2) }} CHF</p>
        </div>
        <div>
            <p class="text-sm text-slate-500">Bekannt bezahlt</p>
            <p class="mt-1 font-semibold">{{ number_format($trip->paid_amount_chf, 2) }} CHF</p>
        </div>
        <div>
            <p class="text-sm text-slate-500">Bekannter Restbetrag</p>
            <p class="mt-1 font-semibold">{{ number_format($trip->open_amount_chf, 2) }} CHF</p>
        </div>
    </div>
    @foreach ($trip->unclear_balances as $booking)
        <p class="mt-3 text-sm text-amber-800">
            {{ $booking->title }} · Anzahlung unbekannt. Der Restbetrag ist in der Summe noch nicht enthalten.
            @if ($canEdit)<a href="{{ route('bookings.edit', $booking) }}#deposit_amount" class="underline">Anzahlung ergänzen</a>@endif
        </p>
    @endforeach
    @foreach ($trip->bookings->where('booking_status', 'cancelled') as $booking)
        <p class="mt-3 text-sm"><strong>{{ $booking->title }} · Storniert</strong><br>
            Stornogebühr {{ $booking->cancellation_fee === null ? 'ungeklärt' : number_format($booking->cancellation_fee, 2).' '.$booking->currency.' · '.((float) $booking->cancellation_fee === 0.0 ? 'keine Gebühr' : ($booking->fee_settled ? 'beglichen' : 'offen')) }} ·
            Erstattung {{ $booking->refund_amount === null ? 'ungeklärt' : number_format($booking->refund_amount, 2).' '.$booking->currency.' · '.((float) $booking->refund_amount === 0.0 ? 'keine Erstattung' : ($booking->refund_received ? 'erhalten' : 'ausstehend')) }}
        </p>
    @endforeach
    <p class="mt-4 text-xs text-slate-500">Währungsumrechnung mit festen Kursen: {{ config('exchange.source') }}.</p>
</section>
