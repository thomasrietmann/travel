@props(['name'])
<svg {{ $attributes->class('ui-icon') }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    @switch($name)
        @case('tagesplan') <rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18m-14 5h3m3 0h2"/> @break
        @case('bookings') <path d="M3 6h18v4a2 2 0 0 0 0 4v4H3v-4a2 2 0 0 0 0-4Zm12 1v2m0 3v1m0 3v1"/> @break
        @case('tasks') <rect x="3" y="4" width="18" height="16" rx="3"/><path d="m7 12 3 3 7-7"/> @break
        @case('documents') <path d="M3 7a2 2 0 0 1 2-2h5l2 3h7a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/> @break
        @case('payments') <rect x="2.5" y="5" width="19" height="14" rx="3"/><path d="M3 10h18M6 15h4"/> @break
        @case('overview') <circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-9v.1"/> @break
        @case('pin') <path d="M19 10c0 5-7 11-7 11S5 15 5 10a7 7 0 1 1 14 0Z"/><circle cx="12" cy="10" r="2.5"/> @break
        @case('clock') <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/> @break
        @case('arrow') <path d="M4 12h15m-6-6 6 6-6 6"/> @break
        @case('plus') <path d="M12 5v14M5 12h14"/> @break
        @case('search') <circle cx="10.5" cy="10.5" r="6"/><path d="m15 15 5 5"/> @break
    @endswitch
</svg>
