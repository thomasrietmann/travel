<section id="bookings" tabindex="-1" class="surface overflow-hidden">
    <header class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 p-5">
        <h2 class="text-lg font-semibold">Buchungen</h2>
        @if ($canEdit)<a href="{{ route('trips.bookings.create', $trip) }}" class="ui-primary">Neue Buchung</a>@endif
    </header>
    @if ($canEdit) @include('imports.upload') @endif
    <h3 class="sr-only">Buchungsliste ({{ $trip->bookings->count() }})</h3>
    <ul class="divide-y divide-slate-200">
        @forelse ($trip->bookings as $booking)
            <li>
                <details id="booking-{{ $booking->id }}" class="booking-row">
                    <summary>
                        <span class="booking-title">
                            <span class="booking-icon" aria-hidden="true">{{ $booking->category_icon }}</span>
                            <span class="min-w-0 break-words">
                                <strong>{{ $booking->title }}</strong>
                                <small>{{ $booking->category_label }} · {{ $booking->start_date || $booking->end_date ? $booking->date_range_label : 'Reisedaten offen' }}</small>
                            </span>
                        </span>
                        <span class="booking-totals">
                            {{ number_format((float) $booking->amount, 2) }} {{ $booking->currency }}
                            <small>{{ $booking->booking_status_label }} · {{ $booking->payment_status_label }}</small>
                        </span>
                    </summary>
                    <div class="booking-facts">
                        <dl>
                            @if ($booking->provider)
                                <dt>Anbieter</dt><dd class="mb-2">{{ $booking->provider }}</dd>
                            @endif
                            <dt>Buchungsreferenz</dt>
                            <dd>{{ $booking->booking_reference ?: 'Unbekannt' }}</dd>
                        </dl>
                        <dl>
                            <dt>Zahlung</dt>
                            <dd>
                                @if ($booking->currency !== 'CHF')<span class="block">{{ number_format($booking->amount_chf, 2) }} CHF</span>@endif
                                @if ($booking->booking_status === 'cancelled')
                                    <a href="#payments" class="text-link">Stornoabrechnung ansehen</a>
                                @elseif ($booking->payment_status === 'partially_paid' && $booking->deposit_amount !== null)
                                    <span class="block">Anzahlung {{ number_format((float) $booking->deposit_amount, 2) }} {{ $booking->currency }}</span>
                                    Offen {{ number_format($booking->open_amount, 2) }} {{ $booking->currency }}
                                @elseif ($booking->payment_status === 'partially_paid')
                                    Restbetrag ungeklärt
                                @elseif ($booking->payment_status === 'unpaid')
                                    Offen {{ number_format($booking->open_amount, 2) }} {{ $booking->currency }}
                                @else
                                    {{ $booking->payment_status_label }}
                                @endif
                                @if ($booking->booking_status !== 'cancelled' && $booking->payment_status !== 'paid' && $booking->open_amount !== 0.0)
                                    <span class="block">{{ $booking->due_date ? 'Zahlung bis '.$booking->due_date->format('d.m.Y') : 'Zahlungsfrist unbekannt' }}</span>
                                @endif
                                @if ($booking->booking_status !== 'cancelled' && $booking->cancellation_deadline?->gte(today()))
                                    <span class="block">Storno bis {{ $booking->cancellation_deadline->format('d.m.Y') }}</span>
                                @endif
                            </dd>
                        </dl>
                        @if ($booking->documents->isNotEmpty())
                            <div>
                                @foreach ($booking->documents as $file)
                                    <a class="text-link block py-1" href="{{ route('documents.download', $file) }}">Beleg öffnen · {{ $file->title }}</a>
                                @endforeach
                            </div>
                        @endif
                        @if ($canEdit)
                            <a href="{{ route('bookings.edit', $booking) }}" class="text-link justify-self-start py-1 sm:col-start-2 sm:justify-self-end" aria-label="{{ $booking->title }} bearbeiten">Bearbeiten</a>
                        @endif
                    </div>
                </details>
            </li>
        @empty
            <li class="p-5 text-sm text-slate-600">Keine Buchungen vorhanden.</li>
        @endforelse
    </ul>
</section>
