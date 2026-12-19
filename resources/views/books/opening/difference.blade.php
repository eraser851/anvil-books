{{--
    When the opening lines don't balance: the choice to put the difference in opening
    balance equity, or to correct the lines (the default). Never chosen for the person.
      totals  App\Opening\OpeningTotals
      choice  "obe" or "fix"
--}}
@if (! $totals->isBalanced() && $totals->offerAccount !== null)
    @php($offer = $totals->difference->negated())
    <fieldset class="panel-inset field" id="obe-choice"><legend class="field-label">The difference, {{ $totals->difference->abs()->format() }}</legend>
        <input type="hidden" name="difference_seen" value="{{ $totals->difference->minor() }}">
        <div class="choice-stack">
            <label class="choice"><input type="radio" name="difference" value="obe" @checked($choice === 'obe')> <span><strong>Put it in {{ $totals->offerAccount->code }} {{ $totals->offerAccount->name }}</strong><span class="help">A {{ $offer->isNegative() ? 'credit' : 'debit' }} line of {{ $offer->abs()->plain() }} is added, named on the entry and on the balance sheet. It is the owner's stake brought in.</span></span></label>
            <label class="choice"><input type="radio" name="difference" value="fix" @checked($choice !== 'obe')> <span><strong>I'll correct the lines</strong><span class="help">Nothing is added; the entry posts only when it balances.</span></span></label>
        </div>
    </fieldset>
@endif
