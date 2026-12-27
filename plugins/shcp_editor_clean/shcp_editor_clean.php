<?php
// SPDX-License-Identifier: MIT

/**
 * TinyMCE 5.10.9 has no free fix for GHSA-vg35-5wq7-3x7w, GHSA-q742-qvgc-gc2f and
 * GHSA-w9jx-4g6g-rp7x. The server's washer covers what Roundcube puts into the editor;
 * this plugin covers what the browser does: paste, drop, source view and every other
 * setContent/insertContent rebuilds the HTML from an allowlist before TinyMCE parses it.
 * shcp_sso requires it, so every SHCP webmail loads it without a config change.
 */
final class shcp_editor_clean extends rcube_plugin
{
    public function init(): void
    {
        // Every HTML page: shcp_sso first runs on the login task, and an editor may open on any later one.
        $this->include_script('shcp_editor_clean.js');
    }
}
