<?php
/**
 * flashAny() — pops one pending flash message as ['type'=>..,'msg'=>..,'text'=>..] or null.
 * Several pages were written to call flash() with no arguments, but config.php's flash()
 * requires a key and throws a TypeError (blank page). Use this instead.
 */
if (!function_exists('flashAny')) {
    function flashAny(): ?array {
        if (session_status() === PHP_SESSION_NONE) @session_start();
        foreach (['success','error','warning','info'] as $k) {
            if (!empty($_SESSION['flash'][$k])) {
                $m = (string)$_SESSION['flash'][$k];
                unset($_SESSION['flash'][$k]);
                return ['type' => $k === 'error' ? 'danger' : $k, 'msg' => $m, 'text' => $m];
            }
        }
        return null;
    }
}
