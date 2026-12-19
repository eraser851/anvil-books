{{--
    The books' part of Settings > General (the platform's page includes the view that
    config('anvil.views.general') names), for the owner only like the rest of the page:
    the currency, shown and never changed (F6), and the fiscal year's first month (F9),
    which changes here until the first entry posts and is shown only after that.
    Its own form, apart from the time zone's, with its own error bag ("books").
--}}
@use('App\Install\CurrencyStep')
@use('App\Install\FiscalYearStep')
@use('App\Http\Books\Figures')
@inject('books', 'App\Support\BooksSettings')
@php
    $startMonth = $books->fiscalYearStartMonth();
    $monthMayChange = $books->fiscalYearMayChange();
    $booksErrors = $errors->getBag('books');
    $chosenMonth = (int) old('fiscal_year_start_month', $startMonth);
    $opening = \App\Models\LedgerEntry::query()->where('kind', 'opening')->first();
    $openingDate = $opening === null ? null : \App\Ledger\Dates::plain($opening->entry_date);
@endphp
<div class="stack-lg books-general">
    @if (session('books-status'))
        <div class="notice success" role="status">
            <strong>{{ session('books-status') }}</strong>
        </div>
    @endif

    @include('anvil-ui::partials.error-summary', ['title' => 'The fiscal year was not changed', 'bag' => 'books', 'fields' => ['fiscal_year_start_month' => $monthMayChange ? 'field-fiscal-year' : null]])

    <section class="panel" aria-labelledby="books-set">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">The books</p>
                <h2 id="books-set">Currency and fiscal year</h2>
            </div>
            <span class="chip">Owner only</span>
        </div>

        @if ($monthMayChange)
            <form method="post" action="{{ route('general.books.update') }}" class="stack" novalidate>
                @csrf
                <dl class="figure-rows">
                    <div><dt>Currency</dt><dd>{{ CurrencyStep::label($books->currency()) }}</dd></div>
                </dl>
                <div class="field narrow">
                    <label for="field-fiscal-year">The fiscal year starts on the first day of</label>
                    <select id="field-fiscal-year"
                            name="fiscal_year_start_month"
                            aria-describedby="field-fiscal-year-help @if ($booksErrors->has('fiscal_year_start_month')) field-fiscal-year-error @endif"
                            @if ($booksErrors->has('fiscal_year_start_month')) aria-invalid="true" @endif>
                        @foreach (FiscalYearStep::MONTHS as $number => $month)
                            <option value="{{ $number }}" @selected($chosenMonth === $number)>{{ $month }}</option>
                        @endforeach
                    </select>
                    <p class="help" id="field-fiscal-year-help">It can be changed until the first entry is posted.</p>
                    @if ($booksErrors->has('fiscal_year_start_month'))
                        <p class="error" id="field-fiscal-year-error">{{ $booksErrors->first('fiscal_year_start_month') }}</p>
                    @endif
                </div>
                <div class="cluster">
                    <button type="submit" class="button secondary">Save the fiscal year</button>
                </div>
            </form>
        @else
            <dl class="figure-rows">
                <div><dt>Currency</dt><dd>{{ CurrencyStep::label($books->currency()) }}</dd></div>
                <div><dt>Fiscal year starts</dt><dd>{{ FiscalYearStep::MONTHS[$startMonth] }}</dd></div>
                @if ($opening !== null)
                    <div><dt>Books' start date</dt><dd><time datetime="{{ $openingDate }}">{{ Figures::words($openingDate) }}</time>, the opening entry (<a class="entry-no" href="{{ route('opening') }}">{{ $opening->number }}</a>)</dd></div>
                @endif
            </dl>
        @endif

        <p class="card-foot help">Chosen at setup. The currency never changes, and Anvil Books never converts between currencies. The fiscal year's first month is fixed once anything is posted.</p>
    </section>
</div>
