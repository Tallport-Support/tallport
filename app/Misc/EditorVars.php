<?php

namespace App\Misc;

/**
 * The variables an editor's Insert Variable menu offers ({%customer.fullName%} and the like), by
 * group (js/app/mailboxemail.js and the other editors); modules add theirs through the editor.vars filter.
 */
class EditorVars
{
    /**
     * Group => [variable => its name], leaving out the variables whose names start with one of
     * $exclude (and groups left empty).
     */
    public static function groups(array $exclude = [])
    {
        $groups = \Eventy::filter('editor.vars', [
            __('Mailbox') => [
                'mailbox.email' => __('Email'),
                'mailbox.name' => __('Name'),
                'mailbox.fromName' => __('From name'),
            ],
            __('Conversation') => [
                'conversation.number' => __('Number'),
            ],
            __('Customer') => [
                'customer.fullName' => __('Full Name'),
                'customer.firstName' => __('First Name'),
                'customer.lastName' => __('Last Name'),
                'customer.email' => __('Email Address'),
                'customer.company' => __('Company'),
            ],
            __('User') => [
                'user.fullName' => __('Full Name'),
                'user.firstName' => __('First Name'),
                'user.lastName' => __('Last Name'),
                'user.jobTitle' => __('Job Title'),
                'user.phone' => __('Phone Number'),
                'user.email' => __('Email Address'),
                'user.photoUrl' => __('Profile Photo (URL)'),
            ],
        ]);
        foreach ($groups as $group => $group_vars) {
            foreach (array_keys($group_vars) as $var_name) {
                foreach ($exclude as $excluded) {
                    if (str_starts_with($var_name, $excluded)) {
                        unset($groups[$group][$var_name]);
                    }
                }
            }
            if (!$groups[$group]) {
                unset($groups[$group]);
            }
        }

        return $groups;
    }

    /**
     * The groups as an editor's menu lists them: [{label, vars: [{name, label}]}] (see groups()).
     */
    public static function menu(array $exclude = [])
    {
        $menu = [];
        foreach (self::groups($exclude) as $group => $vars) {
            $menu[] = ['label' => $group, 'vars' => array_map(fn ($name, $text) => ['name' => $name, 'label' => $text], array_keys($vars), $vars)];
        }

        return $menu;
    }
}
