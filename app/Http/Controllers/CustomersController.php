<?php

namespace App\Http\Controllers;

use App\Customer;
use App\Email;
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
     * Customers ajax search.
     */
    public function ajaxSearch(Request $request)
    {
        $response = [
            'results'    => [],
            'pagination' => ['more' => false],
        ];

        $q = $request->q;

        $user = auth()->user();
        $limited_visibility = config('app.limit_user_customer_visibility') && !$user->isAdmin();

        $join_emails = false;
        if ($request->search_by == 'all' || $request->search_by == 'email' || $request->exclude_email) {
            $join_emails = true;
        }

        $select_list = ['customers.id', 'first_name', 'last_name'];
        if ($join_emails) {
            if ($limited_visibility) {
                // https://github.com/freescout-help-desk/freescout/issues/5032
                $select_list[] = \DB::raw('MAX('.\DB::getTablePrefix().'emails.email)');
            } else {
                $select_list[] = 'emails.email';
            }
        }
        if ($request->show_fields == 'phone') {
            $select_list[] = 'phones';
        }
        $customers_query = Customer::select($select_list);

        if ($join_emails) {
            if ($request->allow_non_emails) {
                $customers_query->leftJoin('emails', 'customers.id', '=', 'emails.customer_id');
            } else {
                $customers_query->join('emails', 'customers.id', '=', 'emails.customer_id');
            }
        }

        $customers_query->where(function ($query) use ($q, $request) {
            if ($request->search_by == 'all' || $request->search_by == 'email') {
                $query->where('emails.email', 'like', '%'.$q.'%');
            }
            if ($request->exclude_email) {
                $query->where('emails.email', '<>', $request->exclude_email);
            }
            if ($request->exclude_id) {
                $query->where('customers.id', '<>', $request->exclude_id);
            }
            if ($request->search_by == 'all' || $request->search_by == 'name') {
                $query->orWhere('first_name', 'like', '%'.$q.'%')
                    ->orWhere('last_name', 'like', '%'.$q.'%')
                    ->orWhere(!\Helper::isMySql() ? \DB::raw('(first_name || \' \' || last_name)') : \DB::raw('CONCAT(first_name, " ", last_name)'), 'like', '%'.$q.'%');
            }
            if ($request->search_by == 'phone') {
                $phone_numeric = \Helper::phoneToNumeric($q);
                if (!$phone_numeric) {
                    $phone_numeric = $q;
                }
                $query->where('customers.phones', 'like', '%'.$phone_numeric.'%');
            }
        });

        if ($limited_visibility) {
            $mailbox_ids = $user->mailboxesIdsCanView();
            
            $customers_query->join('conversations', 'conversations.customer_id', '=', 'customers.id');
            $customers_query->whereIn('conversations.mailbox_id', $mailbox_ids);
            $customers_query->groupby('customers.id');
        }

        $customers = $customers_query->paginate(20);

        foreach ($customers as $customer) {
            $id = '';
            $text = '';

            if ($request->show_fields != 'all') {
                switch ($request->show_fields) {
                    case 'email':
                        $text = $customer->email;
                        break;
                    case 'name':
                        $text = $customer->getFullName();
                        break;
                    case 'phone':
                        // Get phone which matches
                        $phones = $customer->getPhones();
                        foreach ($phones as $phone) {
                            $phone_numeric = \Helper::phoneToNumeric($q);
                            if (strstr($phone['value'], $q) || strstr($phone['n'] ?? '', $phone_numeric)) {
                                $text = $phone['value'];
                                if ($customer->getFullName()) {
                                    $text .= ' — '.$customer->getFullName();
                                }
                                $id = $phone['value'];
                                break;
                            }
                        }
                        break;
                    default:
                        $text = $customer->getNameAndEmail();
                        break;
                }
            } else {
                $text = $customer->getNameAndEmail();
            }

            if (!$id) {
                if (!empty($request->use_id)) {
                    $id = $customer->id;
                } else {
                    // https://github.com/freescout-helpdesk/freescout/issues/4057
                    $id = $customer->email ?? $customer->getMainEmail();
                }
            }
            $response['results'][] = [
                'id'   => $id,
                'text' => $text,
            ];
        }

        $response['pagination']['more'] = $customers->hasMorePages();

        return \Response::json($response);
    }

    /**
     * Ajax controller.
     */
    public function ajax(Request $request)
    {
        $response = [
            'status' => 'error',
            'msg'    => '', // this is error message
        ];

        $user = auth()->user();

        switch ($request->action) {

            // Change conversation customer.
            case 'create':
                $validator_config = [
                    'first_name' => 'required|string|max:255',
                    'last_name'  => 'nullable|string|max:255',
                    'email'      => 'required|email|unique:emails,email',
                ];

                $limited_visibility = config('app.limit_user_customer_visibility') && !$user->isAdmin();
                if ($limited_visibility) {
                    $validator_config['email'] = 'required|email';
                }

                // First name or email must be specified.
                $validator = Validator::make($request->all(), $validator_config);

                if ($validator->fails()) {
                    foreach ($validator->errors()->getMessages() as $errors) {
                        foreach ($errors as $field => $message) {
                            $response['msg'] .= $message.' ';
                        }
                    }
                }

                if (!$response['msg'] && $limited_visibility) {
                    $existing_email = Email::where('email', $request->email)->first();

                    if ($existing_email
                        && $existing_email->customer
                        && !$user->can('view', $existing_email->customer)
                    ) {
                        $response['msg'] .= __('The specified email belongs to a customer from an inaccessible mailbox.');
                    }
                }

                if (!$response['msg']) {
                    $customer = Customer::create($request->email, $request->all());
                    if ($customer) {
                        session()->put('user_created_customer', $customer->id);

                        $response['email']  = $request->email;
                        $response['status'] = 'success';
                    }
                }
                break;

            // An address emails couldn't reach: cleared by an agent who sees the customer.
            case 'clear_delivery_problem':
                $email = Email::find((int) $request->email_id);
                if (!$email || !$email->customer || !$user->can('view', $email->customer)) {
                    $response['msg'] = __('Not enough permissions');
                    break;
                }
                $email->delivery_problem = null;
                $email->save();
                $response['status'] = 'success';
                break;

            // Their language, set in the conversation's sidebar (replies are translated into it,
            // App\Ai\ChatTranslation); none: detected from their next message.
            case 'set_language':
                $customer = Customer::find((int) $request->customer_id);
                if (!$customer || !$user->can('view', $customer)) {
                    $response['msg'] = __('Not enough permissions');
                    break;
                }
                $language = (string) $request->language;
                if ($language !== '' && !\App\Ai\Settings::isLanguage($language)) {
                    $response['msg'] = __('Error occurred');
                    break;
                }
                $customer->language = $language ?: null;
                $customer->save();
                $response['status'] = 'success';
                break;

            default:
                $response['msg'] = 'Unknown action';
                break;
        }

        if ($response['status'] == 'error' && empty($response['msg'])) {
            $response['msg'] = 'Unknown error occurred';
        }

        return \Response::json($response);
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