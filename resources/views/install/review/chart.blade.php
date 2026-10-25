{{--
    The review page's row for Books' chart-of-accounts step (App\Install\ChartStep).
      answers  choice
--}}
@use('App\Install\ChartStep')
<tr>
                        <th scope="row">Chart of accounts</th>
                        <td>{{ ChartStep::CHOICES[$answers['choice']]['label'] }}</td>
                    </tr>
