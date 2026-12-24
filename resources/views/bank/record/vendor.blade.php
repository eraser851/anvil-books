{{--
    The vendor of an expense, a vendor's refund or a tax payment.
      label, none  the field's words, and what choosing nobody says
      help         a sentence under it
--}}
<div class="field span-2"><label for="x-vendor">{{ $label }}</label><select id="x-vendor" name="vendor" {!! $problems->attributesWithHelp('x-vendor') !!}>
    <option value="">{{ $none }}</option>
    @foreach ($vendors as [$id, $words])
        <option value="{{ $id }}" @selected((string) $id === $form->vendor)>{{ $words }}</option>
    @endforeach
</select><p class="help" id="x-vendor-help">{{ $help }}</p>@include('books.partials.field-error', ['id' => 'x-vendor'])</div>
