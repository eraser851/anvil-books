@extends('anvil-ui::layouts.app')

{{--
    A customer that wasn't retired: it owes something or holds credit (ContactsController@retire;
    mockups/books-0.7, customer-retire-refused). Each refusal's first sentence is its heading.
      contact  App\Models\Contact
      refused  App\Ledger\Refused
--}}

@section('title', 'Retire '.$contact->name)
@section('eyebrow', $contact->is_customer ? 'Customer' : 'Contacts')
@section('heading', $contact->name)

@section('content')
    <div class="stack-lg">
        @foreach ($refused->refusals() as $refusal)
            @php([$first, $rest] = str_contains($refusal->sentence, "wasn't retired. ") ? [strstr($refusal->sentence, "wasn't retired. ", true)."wasn't retired", substr(strstr($refusal->sentence, "wasn't retired. "), strlen("wasn't retired. "))] : array_pad(explode('. ', $refusal->sentence, 2), 2, ''))
            <div class="notice danger" role="alert"><strong>{{ rtrim($first, '.') }}.</strong> {{ $rest }}</div>
        @endforeach
        <section class="panel" aria-labelledby="ct-retire">
            <div class="panel-heading"><div><p class="eyebrow">Retiring</p><h2 id="ct-retire">Retire this customer</h2></div></div>
            <p>A retired customer takes no new invoice and stays on every report and document that names it. A customer can be retired once it owes nothing and holds no credit.</p>
            <div class="cluster card-foot">
                @if (\Illuminate\Support\Facades\Route::has('sales.customer') && (auth()->user()?->can('view-books') ?? false))
                    <a class="button primary" href="{{ route('sales.customer', $contact) }}">Back to the customer</a>
                @endif
                <a class="button secondary" href="{{ route('contacts.show', $contact) }}">The contact's page</a>
            </div>
        </section>
    </div>
@endsection
