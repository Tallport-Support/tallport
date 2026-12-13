<?php

namespace App\Jmap;

/**
 * Why a /set couldn't create, update or destroy one object (RFC 8620 5.3): notFound, forbidden,
 * invalidPatch, invalidProperties (with the properties)… The others in the call go on.
 */
class SetError extends \Exception
{
    public $type;

    public $properties;

    /**
     * Why each property was refused, in the user's language (Tallport's), for a form to show beside it.
     */
    public $messages;

    public function __construct($type, $description = '', array $properties = [], array $messages = [])
    {
        parent::__construct($description);
        $this->type = $type;
        $this->properties = $properties;
        $this->messages = $messages;
    }

    public function toArray()
    {
        return array_filter([
            'type'        => $this->type,
            'description' => $this->getMessage(),
            'properties'  => $this->properties,
            'messages'    => $this->messages,
        ]);
    }
}
