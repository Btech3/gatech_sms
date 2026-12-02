<?php

// The work of this to the application is to define an enumeration called LoginOutcome that represents the possible outcomes of a login attempt in the authentication process. It has three cases: Authenticated, InvalidCredentials, and Locked. This enum can be used to indicate the result of a login attempt, allowing the application to handle different scenarios accordingly.

namespace App\Enums\Auth;

enum LoginOutcome
{
    case Authenticated;
    case InvalidCredentials;
    case Locked;
}
