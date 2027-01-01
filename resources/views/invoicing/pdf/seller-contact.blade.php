{{-- The business's phone, then its email, under its address on a document (the approved 0.14 sheets). One that is null prints nothing. --}}
@if ($seller['phone'] !== null)
<p class="p-contact">{{ $seller['phone'] }}</p>
@endif
@if ($seller['email'] !== null)
<p class="p-contact">{{ $seller['email'] }}</p>
@endif
