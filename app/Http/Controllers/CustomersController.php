<?php

namespace App\Http\Controllers;

use App\Customer;
use Illuminate\Http\Request;
use Validator;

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

    /**
     * Their photo, sent from Edit Profile (the rest is saved with Customer/set): resized and kept
     * as their own (not replaced by one looked up online).
     */
    public function photo($id, Request $request)
    {
        $customer = Customer::findOrFail($id);

        $this->checkLimitVisibility($customer);

        $validator = Validator::make($request->all(), [
            'photo' => 'required|image|mimes:jpeg,png,jpg,gif',
        ], [], [
            'photo' => __('Photo'),
        ]);
        if ($validator->fails()) {
            return \Response::json(['status' => 'error', 'msg' => $validator->errors()->first()]);
        }
        $file = $request->file('photo');
        $path_url = $customer->savePhoto($file->getRealPath() ?: $file->getPathname(), $file->getMimeType());
        if (!$path_url) {
            return \Response::json(['status' => 'error', 'msg' => __('Error occurred processing the image. Make sure that PHP GD extension is enabled.')]);
        }
        $customer->photo_url = $path_url;
        $customer->photo_type = Customer::PHOTO_TYPE_UKNOWN;
        $customer->save();
        \Eventy::action('customer.updated', $customer);

        return \Response::json(['status' => 'success', 'photoUrl' => $customer->getPhotoUrl()]);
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