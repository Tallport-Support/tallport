<?php

namespace App\Jmap;

/**
 * A method's error (RFC 8620 3.6.2): the call is answered with ["error", {type, description}, id]
 * and the request goes on with the next call.
 */
class MethodError extends \Exception
{
    public $type;

    public function __construct($type, $description = null)
    {
        parent::__construct((string) $description);
        $this->type = $type;
    }

    public function toArray()
    {
        return array_filter(['type' => $this->type, 'description' => $this->getMessage()], fn ($value) => $value !== '');
    }
}
