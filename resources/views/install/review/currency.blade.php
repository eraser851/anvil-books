{{--
    The review page's row for Books' currency step (App\Install\CurrencyStep).
      answers  currency
--}}
@use('App\Install\CurrencyStep')
<tr>
                        <th scope="row">Currency</th>
                        <td>{{ CurrencyStep::label($answers['currency']) }}</td>
                    </tr>
