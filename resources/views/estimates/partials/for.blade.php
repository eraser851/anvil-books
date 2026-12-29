{{--
    Who an estimate is for, by the name printed on it, with a link to the customer's page, or to the
    contact's while they are not one.
      estimate  App\Models\Estimate
      contact   App\Models\Contact, or null
--}}
@if ($contact === null){{ $estimate->to_name }}@elseif ($contact->is_customer)<a href="{{ route('sales.customer', $contact) }}">{{ $estimate->to_name }}</a>@else<a href="{{ route('contacts.show', $contact) }}">{{ $estimate->to_name }}</a> <span class="doc-ref">Not a customer yet</span>@endif
