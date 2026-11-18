@extends('anvil-ui::layouts.app')

@section('title', 'Design system')
@section('eyebrow', 'Development')
@section('heading', 'Design system')

@section('actions')
    <a class="button secondary small" href="{{ route('appearance.edit') }}">Change the look</a>
@endsection

@section('content')
    <div class="stack-lg">
        <p class="muted">Every component in the current theme. Switch theme and mode in the sidebar to check each one.</p>

        {{-- Typography --}}
        <section class="panel" aria-labelledby="d-type">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Text</p>
                    <h2 id="d-type">Typography</h2>
                </div>
            </div>
            <div class="type-sample">
                <h1>Heading one, the page title</h1>
                <h2>Heading two, a section</h2>
                <h3>Heading three, a group</h3>
                <h4>Heading four, a label</h4>
                <p>Body text is easy to read at any size. A <a href="#d-type">link looks like this</a>, and <code>code looks like this</code>.</p>
                <p class="muted">Secondary text is for captions, hints and labels.</p>
                <p>Amounts line up in columns: <span class="amount">$1,234.56</span> and <span class="amount">$987.65</span>.</p>
            </div>
        </section>

        {{-- Buttons --}}
        <section class="panel" aria-labelledby="d-buttons">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Actions</p>
                    <h2 id="d-buttons">Buttons</h2>
                </div>
            </div>
            <div class="stack">
                <div class="cluster">
                    <button type="button" class="button primary">Save invoice</button>
                    <button type="button" class="button secondary">Cancel</button>
                    <button type="button" class="button danger">Delete draft</button>
                    <a class="button secondary" href="#d-buttons">A link styled as a button</a>
                </div>
                <div class="cluster">
                    <button type="button" class="button primary small">Small primary</button>
                    <button type="button" class="button secondary small">Small secondary</button>
                    <button type="button" class="button primary" disabled>Disabled</button>
                </div>
                <p class="help">One filled button per screen. Everything else is secondary.</p>
            </div>
        </section>

        {{-- Fields --}}
        <section class="panel" aria-labelledby="d-fields">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Forms</p>
                    <h2 id="d-fields">Inputs</h2>
                </div>
            </div>
            <div class="stack">
                <div class="form-grid">
                    <div class="field">
                        <label for="d-client">Client name</label>
                        <input id="d-client" type="text" value="Sample client" autocomplete="off">
                        <p class="help" id="d-client-help">As it appears on the invoice.</p>
                    </div>
                    <div class="field">
                        <label for="d-email">Email address</label>
                        <input id="d-email" type="email" value="not an email" aria-invalid="true" aria-describedby="d-email-error">
                        <p class="error" id="d-email-error">Enter an address like name@example.com.</p>
                    </div>
                    <div class="field">
                        <label for="d-terms">Payment terms</label>
                        <select id="d-terms">
                            <option>Due on receipt</option>
                            <option selected>Net 15</option>
                            <option>Net 30</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="d-date">Due date</label>
                        <input id="d-date" type="date" value="2026-11-15">
                    </div>
                    <div class="field">
                        <label for="d-locked">Invoice number</label>
                        <input id="d-locked" type="text" value="INV-0042" disabled>
                    </div>
                    <div class="field">
                        <label for="d-color">Accent color</label>
                        <div class="color-field">
                            <input id="d-color" type="color" value="#1d5fbf" aria-label="Pick an accent color">
                            <input type="text" value="#1d5fbf" aria-label="Accent color as a hex value">
                        </div>
                    </div>
                </div>
                <div class="field">
                    <label for="d-notes">Notes</label>
                    <textarea id="d-notes" placeholder="Anything the client should know"></textarea>
                </div>
                <fieldset class="field">
                    <legend>Send by</legend>
                    <div class="choice-row">
                        <label class="choice"><input type="radio" name="d-send" checked> Email</label>
                        <label class="choice"><input type="radio" name="d-send"> Print</label>
                    </div>
                </fieldset>
                <label class="choice"><input type="checkbox" checked> Send a copy to me</label>
            </div>
        </section>

        {{-- Table and status pills. One tag style (PM18): .status and .pill are in sentence case,
             with the words exactly as written here; the stylesheet adds no capitals. --}}
        <section class="panel" aria-labelledby="d-table">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Receivables</p>
                    <h2 id="d-table">Table and status pills</h2>
                </div>
                <button type="button" class="button primary small">New invoice</button>
            </div>
            <div class="table-wrap">
                <table class="table-stack">
                    <caption>Sample invoices</caption>
                    <thead>
                        <tr>
                            <th scope="col">Invoice</th>
                            <th scope="col">Client</th>
                            <th scope="col">Status</th>
                            <th scope="col" class="numeric">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td data-label="Invoice">INV-0042</td>
                            <td data-label="Client">Sample client</td>
                            <td data-label="Status"><span class="status success">Paid</span></td>
                            <td class="numeric" data-label="Amount">$1,240.00</td>
                        </tr>
                        <tr>
                            <td data-label="Invoice">INV-0043</td>
                            <td data-label="Client">Another client</td>
                            <td data-label="Status"><span class="status warning">Due soon</span></td>
                            <td class="numeric" data-label="Amount">$860.50</td>
                        </tr>
                        <tr aria-selected="true">
                            <td data-label="Invoice">INV-0044</td>
                            <td data-label="Client">Third client</td>
                            <td data-label="Status"><span class="status">Sent</span></td>
                            <td class="numeric" data-label="Amount">$2,975.00</td>
                        </tr>
                        <tr>
                            <td data-label="Invoice">INV-0041</td>
                            <td data-label="Client">Fourth client</td>
                            <td data-label="Status"><span class="status danger">Overdue</span></td>
                            <td class="numeric" data-label="Amount">$415.25</td>
                        </tr>
                        <tr>
                            <td data-label="Invoice">INV-0045</td>
                            <td data-label="Client">Fifth client</td>
                            <td data-label="Status"><span class="status neutral">Draft</span></td>
                            <td class="numeric" data-label="Amount">$120.00</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="3">Total</td>
                            <td class="numeric" data-label="Amount">$5,610.75</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="help">The highlighted row is selected.</p>
        </section>

        {{-- Notices --}}
        <section class="panel" aria-labelledby="d-notices">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Feedback</p>
                    <h2 id="d-notices">Notices</h2>
                </div>
            </div>
            <div class="stack">
                <div class="notice info" role="status">
                    <strong>For your information</strong>
                    Finalized invoices cannot be edited. Corrections are new records. <a href="#d-notices">Learn more</a>.
                </div>
                <div class="notice success" role="status">
                    <strong>Saved</strong>
                    Invoice INV-0042 was marked as paid.
                </div>
                <div class="notice warning" role="status">
                    <strong>Needs attention</strong>
                    Two invoices are due within the next three days.
                </div>
                <div class="notice danger" role="alert">
                    <strong>Could not send</strong>
                    The email server did not accept the message. Nothing was sent.
                </div>
            </div>
        </section>

        {{-- Cards --}}
        <section aria-labelledby="d-cards">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Layout</p>
                    <h2 id="d-cards">Cards</h2>
                </div>
            </div>
            <div class="stat-strip">
                <div>
                    <p>Outstanding</p>
                    <strong>$4,250.50</strong>
                    <small>3 invoices</small>
                </div>
                <div>
                    <p>Paid this month</p>
                    <strong>$1,240.00</strong>
                    <small>1 invoice</small>
                </div>
                <div>
                    <p>Overdue</p>
                    <strong>$415.25</strong>
                    <small>1 invoice</small>
                </div>
            </div>
            <div class="grid-2">
                <div class="panel">
                    <h3>A card</h3>
                    <p class="muted">Cards are separated by a hairline, never by heavy shadows.</p>
                </div>
                <div class="panel">
                    <div class="empty-state">
                        <strong>No bills yet</strong>
                        Bills you record will be listed here.
                    </div>
                </div>
            </div>
        </section>

        {{-- Navigation --}}
        <section class="panel" aria-labelledby="d-nav">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Navigation</p>
                    <h2 id="d-nav">Tabs, breadcrumbs and disclosures</h2>
                </div>
            </div>
            <div class="stack">
                <nav class="breadcrumb" aria-label="Breadcrumb">
                    <ol>
                        <li><a href="{{ url('/') }}">Home</a></li>
                        <li><a href="#d-nav">Receivables</a></li>
                        <li aria-current="page">Invoice INV-0042</li>
                    </ol>
                </nav>
                <nav aria-label="Invoice sections">
                    <ul class="tabs">
                        <li><a href="#d-nav" aria-current="page">Details</a></li>
                        <li><a href="#d-nav">Payments</a></li>
                        <li><a href="#d-nav">History</a></li>
                    </ul>
                </nav>
                <details class="disclosure">
                    <summary>More about this invoice</summary>
                    <p>Details stay behind a disclosure so a page can answer one question first.</p>
                </details>
                <p class="help">The sidebar on the left is the main navigation. The current page is marked there.</p>
            </div>
        </section>

        {{-- Tokens --}}
        <section class="panel" aria-labelledby="d-tokens">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Reference</p>
                    <h2 id="d-tokens">Color tokens</h2>
                </div>
            </div>
            <div class="token-grid">
                @foreach (['surface', 'paper', 'line', 'ink', 'muted', 'heading', 'accent', 'accent-ink', 'accent-soft', 'sidebar', 'sidebar-ink', 'sidebar-muted', 'sidebar-active', 'success', 'warning', 'danger', 'accent-100', 'accent-200', 'accent-300', 'accent-400', 'accent-500', 'accent-600', 'accent-700', 'accent-800', 'accent-900', 'focus', 'sidebar-accent', 'sidebar-warning', 'sidebar-danger'] as $token)
                    <div class="token token-{{ $token }}">
                        <i aria-hidden="true"></i>
                        <code>--{{ $token }}</code>
                    </div>
                @endforeach
            </div>
        </section>
    </div>
@endsection
