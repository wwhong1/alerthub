<?php

namespace App\Pipeline;

enum HandlerResult
{
    case CONTINUE;
    case QUIT;
    case SKIP_TO_DISPATCH;
}
