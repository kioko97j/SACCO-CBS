<?php

namespace App\Exceptions;

use Exception;

/** A business-rule violation shown to the user as a 422 with a clear message. */
class BusinessException extends Exception
{
    public function render()
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
