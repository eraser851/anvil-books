{{--
    One of the product's engraved illustrations, inline (see Anvil\Ui\Illustration):
    it takes the theme's quiet ink through currentColor. Decorative only: every file
    carries aria-hidden and focusable="false", and the words beside it say what it shows.

      name  the drawing, a file resources/illustrations/<name>.svg of the application.
            A product without that file shows nothing.
--}}
{{ \Anvil\Ui\Illustration::inline((string) $name) }}
