<?php

namespace App;

/** Shadows the builtin in namespace App: the unqualified call in Entry::unqualifiedCallback binds here. */
function call_user_func(callable $callback, mixed ...$arguments): mixed
{
    return null;
}
