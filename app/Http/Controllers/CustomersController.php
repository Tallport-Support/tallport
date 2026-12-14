<?php

namespace App\Http\Controllers;

use App\Customer;
use Illuminate\Http\Request;

class CustomersController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * A customer's Edit Profile page (drawn by the browser, js/app/customer.js).
     */
    public function update(Request $request, $id)
    {
        return $this->profile($id, 'edit');
    }

    /**
     * A customer's page, drawn by the browser (js/app/customer.js) from the API's answers given
     * with it (App\Misc\BrowserApp::customerData()): conversations, edit, merge or nostr.
     */
    public function profile($id, $tab)
    {
        $customer = Customer::findOrFail($id);

        $this->checkLimitVisibility($customer);

        return view('customers/profile', ['customer' => $customer, 'tab' => $tab]);
    }

    public function checkLimitVisibility($customer, $return_result = false)
    {
        $user = auth()->user();
        
        if (!$user->can('view', $customer)) {
            if (!$return_result) {
                \Helper::denyAccess();
            } else {
                return false;
            }
        }

        return true;
    }

    /**
     * A customer's conversations (drawn by the browser, js/app/customer.js).
     */
    public function conversations($id)
    {
        return $this->profile($id, 'conversations');
    }

    /**
     * Another customer merged into this one (drawn by the browser, js/app/customer.js; merged with
     * Customer/merge).
     */
    public function merge(Request $request, $id)
    {
        return $this->profile($id, 'merge');
    }
}