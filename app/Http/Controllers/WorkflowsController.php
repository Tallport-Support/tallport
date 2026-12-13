<?php

namespace App\Http\Controllers;

use App\Conversation;
use App\Mailbox;
use App\Misc\BrowserApp;
use App\Workflow;
use App\Workflows\Runner;
use Illuminate\Http\Request;

/**
 * Workflows: of a mailbox (Mailbox Settings » Workflows, for admins and
 * users allowed to manage workflows) and of all mailboxes (Manage »
 * Workflows, admins), drawn in the browser and kept with Workflow/*
 * (App\Jmap\Types\Workflows). Manual workflows are run from a
 * conversation's menu (run).
 */
class WorkflowsController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * The list: drawn in the browser (js/app/workflows.js), a mailbox's as a page of its settings.
     */
    public function index($mailbox_id = null)
    {
        $mailbox = $this->editable($mailbox_id);

        return $mailbox
            ? view('mailboxes/workflows', ['mailbox' => $mailbox])
            : view('workflows/index', ['data' => BrowserApp::workflowsData(auth()->user(), (string) \Route::currentRouteName())]);
    }

    public function globalIndex()
    {
        return $this->index(null);
    }

    /**
     * A workflow, or a new one: drawn in the browser (js/app/workflows.js), saved with Workflow/set.
     */
    public function edit($mailbox_id = null, $id = null)
    {
        $mailbox = $this->editable($mailbox_id);
        $workflow = $id ? $this->workflow($mailbox, $id) : null;

        return $mailbox
            ? view('mailboxes/workflow', ['mailbox' => $mailbox, 'workflow' => $workflow])
            : view('workflows/edit', ['workflow' => $workflow, 'data' => BrowserApp::workflowsData(auth()->user(), (string) \Route::currentRouteName())]);
    }

    public function globalEdit($id = null)
    {
        return $this->edit(null, $id);
    }

    public function ajax(Request $request)
    {
        $response = ['status' => 'error', 'msg' => ''];
        $user = auth()->user();

        switch ($request->action) {
            case 'run':
                $workflow = Workflow::find($request->workflow_id);
                $conversation = Conversation::find($request->conversation_id);
                if (!$workflow || !$conversation || $workflow->isAutomatic() || !$workflow->active
                    || ($workflow->mailbox_id && $workflow->mailbox_id != $conversation->mailbox_id)
                    || !$user->can('view', $conversation)
                ) {
                    $response['msg'] = __('Not enough permissions');
                    break;
                }
                Runner::runManual($workflow, [$conversation], $user);
                // Said by the toolbar (public/js/app/toolbar.js).
                $response['msg_success'] = __('Workflow :workflow has run', ['workflow' => $workflow->name]);
                $conversation = Conversation::find($conversation->id);
                if (!$conversation || !$user->can('view', $conversation)) {
                    $response['redirect_url'] = route('mailboxes.view', ['id' => $workflow->mailbox_id ?: $request->mailbox_id]);
                }
                $response['status'] = 'success';
                break;

            default:
                $response['msg'] = 'Unknown action';
                break;
        }

        return \Response::json($response);
    }

    /**
     * The mailbox whose workflows the user edits (null: all mailboxes, admins).
     */
    protected function editable($mailbox_id)
    {
        $user = auth()->user();
        if (!$mailbox_id) {
            if (!$user->isAdmin()) {
                abort(403);
            }

            return null;
        }
        $mailbox = Mailbox::findOrFail($mailbox_id);
        if (!Workflow::canEdit($user, $mailbox)) {
            abort(403);
        }

        return $mailbox;
    }

    protected function workflow(?Mailbox $mailbox, $id)
    {
        return Workflow::where('mailbox_id', $mailbox ? $mailbox->id : null)->findOrFail($id);
    }
}
