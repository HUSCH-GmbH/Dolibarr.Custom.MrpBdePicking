<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

define('CSRFCHECK_WITH_TOKEN', 1);
$res = 0;
if (!empty($_SERVER['CONTEXT_DOCUMENT_ROOT']) && is_file($_SERVER['CONTEXT_DOCUMENT_ROOT'].'/main.inc.php')) {
	$res = include $_SERVER['CONTEXT_DOCUMENT_ROOT'].'/main.inc.php';
}
if (!$res && is_file(__DIR__.'/../../main.inc.php')) {
	$res = include __DIR__.'/../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/usergroups.lib.php';
require_once __DIR__.'/class/bdepin.class.php';

$id = GETPOSTINT('id');
if (!isModEnabled('mrpbdepicking') || !BdePin::canUse($user) || $id !== (int) $user->id) {
	accessforbidden();
}

$langs->load('mrpbdepicking@mrpbdepicking');
$url = dol_buildpath('/mrpbdepicking/bdepin.php', 1);
$pinStore = new BdePin($db);
$action = GETPOST('action', 'aZ09', 2);

/* Actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'savepin') {
	$pin = GETPOST('bdepin', 'password', 2);
	$confirmation = GETPOST('bdepin_confirmation', 'password', 2);
	if ($pin !== $confirmation) {
		setEventMessages($langs->trans('MrpBdePinMismatch'), null, 'errors');
	} else {
		try {
			$pinStore->save($user, $pin);
			setEventMessages($langs->trans('MrpBdePinSaved'), null, 'mesgs');
			header('Location: '.dolBuildUrl($url, array('id' => $id)), true, 303);
			exit;
		} catch (InvalidArgumentException | DomainException | RuntimeException $exception) {
			setEventMessages($langs->trans($exception->getMessage()), null, 'errors');
		}
	}
	unset($pin, $confirmation);
}

/* Views */
$configured = null;
try {
	$configured = $pinStore->isSet($user);
} catch (RuntimeException $exception) {
	setEventMessages($langs->trans('MrpBdePinStorageError'), null, 'errors');
}

$title = $langs->trans('MrpBdePinLogin');
llxHeader('', $title);
print dol_get_fiche_head(user_prepare_head($user), 'mrpbdepickingpin', $langs->trans('User'), -1, 'user');
dol_banner_tab($user, 'id', '', 0);

if ($configured !== null) {
	print '<div class="fichecenter"><div class="underbanner clearboth"></div>';
	print '<p>'.$langs->trans($configured ? 'MrpBdePinConfigured' : 'MrpBdePinNotConfigured').'</p>';
	print '<form method="post" action="'.dol_escape_htmltag(dolBuildUrl($url, array('id' => $id))).'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="savepin">';
	print '<table class="border centpercent">';
	print '<tr><td class="titlefield"><label for="bdepin">'.$langs->trans('MrpBdePinNew').'</label></td>';
	print '<td><input type="password" id="bdepin" name="bdepin" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="new-password" required> ';
	print $langs->trans('MrpBdePinFormat').'</td></tr>';
	print '<tr><td><label for="bdepin_confirmation">'.$langs->trans('MrpBdePinConfirm').'</label></td>';
	print '<td><input type="password" id="bdepin_confirmation" name="bdepin_confirmation" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="new-password" required></td></tr>';
	print '</table><div class="center"><input class="button button-save reposition" type="submit" value="'.$langs->trans('Save').'"></div>';
	print '</form></div>';
}
print dol_get_fiche_end();
llxFooter();
$db->close();
