{{-- A summary of everything that needs fixing, above the form. Each message is repeated by its field. --}}
@if ($errors->any())
    <div class="notice danger" role="alert">
        <strong>Some answers need fixing</strong>
        <ul>
            @foreach ($errors->all() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>
@endif
