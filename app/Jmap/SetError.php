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

    public function __construct($type, $description = '', array $properties = [])
    {
        parent::__construct($description);
        $this->type = $type;
        $this->properties = $properties;
    }

    public function toArray()
    {
        return array_filter([
            'type'        => $this->type,
            'description' => $this->getMessage(),
            'properties'  => $this->properties,
        ]);
    }
}
