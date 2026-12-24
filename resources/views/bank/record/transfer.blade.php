{{--
    A transfer: one side is the line's account, the other is chosen.
      form, out, other, otherAccount, moneyAccounts  App\Http\Banking\TransferRecord::data()
--}}
@use('App\Http\Books\Choices')
@php($otherId = $out ? 't-to' : 't-from')
<div class="doc-head">
    @include('bank.record.fixed', ['id' => 't-date', 'label' => 'Date', 'money' => $out ? 't-from' : 't-to', 'help' => $out ? 'Money went out, so this account is where it came from.' : 'Money came in, so this account is where it went.'])
    <div class="field"><label for="{{ $otherId }}">{{ $out ? 'To' : 'From' }}</label><select id="{{ $otherId }}" name="other" {!! $problems->attributes($otherId) !!}>
        <option value="">Choose an account</option>
        @include('expenses.partials.options', ['groups' => $moneyAccounts, 'chosen' => $other])
        @if ($otherAccount !== null && ! in_array($other, array_map('strval', array_merge(...array_map(static fn (array $group): array => array_column($group['options'], 0), $moneyAccounts))), true))
            <optgroup label="As sent, not offered"><option value="{{ $otherAccount->id }}" selected>{{ Choices::accountLabel($otherAccount) }}</option></optgroup>
        @endif
    </select>@include('books.partials.field-error', ['id' => $otherId])</div>
    <div class="field"><label for="t-ref">Reference</label><input id="t-ref" name="reference" maxlength="100" autocomplete="off" value="{{ $form->reference }}" {!! $problems->attributes('t-ref') !!}>@include('books.partials.field-error', ['id' => 't-ref'])</div>
    @include('bank.record.memo', ['id' => 't-memo', 'memo' => $form->memo])
</div>
<p class="help">Only this side is matched now. The other side waits for the line in that account's own file.</p>
