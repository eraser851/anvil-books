@extends('anvil-ui::layouts.app')

{{--
    A customer or a vendor that wasn't retired: something is owed, or a credit is held (ContactsController@retire;
    mockups/books-0.7, customer-retire-refused; of a vendor, the same said of its bills). Each refusal's first sentence is its heading.
      contact  App\Models\Contact
      refused  App\Ledger\Refused
--}}

@php($ofBills = in_array(App\Ledger\Reasons::VENDOR_HAS_BALANCE, array_column($refused->refusals(), 'reason'), true) && ! in_array(App\Ledger\Reasons::CUSTOMER_HAS_BALANCE, array_column($refused->refusals(), 'reason'), true))

@section('title', 'Retire '.$contact->name)
@section('eyebrow', $ofBills ? 'Vendor' : ($contact->is_customer ? 'Customer' : 'Contacts'))
@section('heading', $contact->name)

@section('content')
    <div class="stack-lg">
        @foreach ($refused->refusals() as $refusal)
            @php([$first, $rest] = str_contains($refusal->sentence, "wasn't retired. ") ? [strstr($refusal->sentence, "wasn't retired. ", true)."wasn't retired", substr(strstr($refusal->sentence, "wasn't retired. "), strlen("wasn't retired. "))] : array_pad(explode('. ', $refusal->sentence, 2), 2, ''))
            <div class="notice danger" role="alert"><strong>{{ rtrim($first, '.') }}.</strong> {{ App\Http\Bills\BillLinks::in($rest) }}</div>
        @endforeach
        <section class="panel" aria-labelledby="ct-retire">
            <div class="panel-heading"><div><h2 id="ct-retire">Retire this {{ $ofBills ? 'vendor' : 'customer' }}</h2></div></div>
            @if ($ofBills)
                <p>A retired vendor takes no new expense and no new bill, and stays on every report and document that names it. A vendor can be retired once nothing is owed to it and it holds no credit of yours.</p>
            @else
                <p>A retired customer takes no new invoice and stays on every report and document that names it. A customer can be retired once it owes nothing and holds no credit.</p>
            @endif
            <div class="cluster card-foot">
                @if ($ofBills && (auth()->user()?->can('view-books') ?? false))
                    <a class="button primary" href="{{ route('expenses.vendors.show', $contact) }}">Back to the vendor</a>
                @elseif (\Illuminate\Support\Facades\Route::has('sales.customer') && (auth()->user()?->can('view-books') ?? false))
                    <a class="button primary" href="{{ route('sales.customer', $contact) }}">Back to the customer</a>
                @endif
                <a class="button secondary" href="{{ route('contacts.show', $contact) }}">The contact's page</a>
            </div>
        </section>
    </div>
@endsection
