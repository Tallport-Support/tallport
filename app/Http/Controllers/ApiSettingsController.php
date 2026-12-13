<?php

namespace App\Http\Controllers;

use App\Api\Webhook;

/**
 * Settings » API & Webhooks: a webhook as a level of its own, drawn in the browser
 * (js/app/apisettings.js, the Webhook objects of the API).
 */
class ApiSettingsController extends Controller
{
    /**
     * A webhook as a level beside API & Webhooks; "new": one to add.
     */
    public function webhook($id)
    {
        $webhook = $id == 'new' ? new Webhook() : Webhook::findOrFail($id);

        return view('settings/view', (new SettingsController())->sectionData('api') + ['webhook' => $webhook]);
    }
}
