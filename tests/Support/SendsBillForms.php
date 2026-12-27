<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;

/**
 * The forms of the pages that record, pay, credit and void bills as a browser
 * sends them: the page is opened, what it shows is read back, some of it is
 * typed over, and it is sent; the question that follows is answered with the
 * fields its own page holds. Every page drawn on the way has strict markup.
 */
trait SendsBillForms
{
    use ReadsBookPages;
    use SendsExpenseForms;

    /** The fields a form page would send, as it opens. @return array<string, mixed> */
    protected function openForm(string $url): array
    {
        $html = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($html, $url);

        return $this->formFields($html);
    }

    /** The form drawn again ("Update totals"), with what the server fills. @param array<string, mixed> $form @return array<string, mixed> */
    protected function updateForm(string $url, array $form, string $button = 'update'): array
    {
        $html = (string) $this->post($url, ['action' => $button] + $form)->assertOk()->getContent();
        $this->assertStrictMarkup($html, "{$url}, updated");

        return $this->formFields($html);
    }

    /** The question a form asks. @param array<string, mixed> $form */
    protected function askThe(string $url, array $form): string
    {
        $html = (string) $this->post($url, $form + ['action' => 'record'])->assertOk()->getContent();
        $this->assertStrictMarkup($html, "the question of {$url}");

        return $html;
    }

    /** Say yes to a question, with the fields its page holds. @param array<string, mixed> $changed */
    protected function answerThe(string $url, string $question, array $changed = []): TestResponse
    {
        return $this->post($url, ['step' => 'confirm'] + array_replace_recursive($this->formFields($question), $changed));
    }

    /** Ask and answer, twice: the second answer changes nothing and leads to the same page. @param array<string, mixed> $form */
    protected function recordTwice(string $url, array $form): TestResponse
    {
        $question = $this->askThe($url, $form);
        $first = $this->answerThe($url, $question)->assertRedirect();
        $this->answerThe($url, $question)->assertRedirect((string) $first->headers->get('Location'));

        return $first;
    }

    /** Void a document through its form and its question, twice. */
    protected function voidThroughThePages(string $url, string $date, string $reason, string $key, bool $copy = false): TestResponse
    {
        $form = $this->openForm($url.($copy ? '?copy=1' : ''));
        $question = (string) $this->post($url, ['key' => $key, 'date' => $date, 'reason' => $reason, 'copy' => $copy ? '1' : '0'] + $form)->assertOk()->getContent();
        $this->assertStrictMarkup($question, "the question of {$url}");
        $first = $this->answerThe($url, $question)->assertRedirect();
        $this->answerThe($url, $question)->assertRedirect((string) $first->headers->get('Location'));

        return $first;
    }
}
