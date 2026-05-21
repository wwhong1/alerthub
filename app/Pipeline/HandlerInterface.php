<?php

namespace App\Pipeline;

interface HandlerInterface
{
    public function handle(WebhookContext $context): HandlerResult;
}
