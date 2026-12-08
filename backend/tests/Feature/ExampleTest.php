<?php

namespace Tests\Feature\ExampleTest;

it('sends guests at the root to the login', function () {
    $this->get('/')->assertRedirect('/login');
});
