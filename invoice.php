<?php
/* Copyright (C) 2026 Krisztian Vanyolai
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       fieldservice/invoice.php
 * \ingroup    fieldservice
 * \brief      Classify a work order as billed and link its customer invoices.
 */

require '../../main.inc.php';
require_once DOL_DOCUMENT_ROOT.'/fichinter/class/fichinter.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/fichinter.lib.php';
require_once __DIR__.'/class/actions_fieldservice.class.php';
require_once __DIR__.'/class/fieldserviceinvoiceservice.class.php';
require_once __DIR__.'/class/fieldserviceworkorderstate.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('companies', 'interventions', 'bills', 'fieldservice@fieldservice'));

$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');

restrictedArea($user, 'ficheinter', $id, 'fichinter');

$billingActions = new ActionsFieldService($db);
if (!$billingActions->canClassifyBilling($user)) {
	accessforbidden();
}

$object = new Fichinter($db);
if ($object->fetch($id) <= 0) {
	dol_print_error($db, $object->error, $object->errors);
	exit;
}
$object->fetch_thirdparty();

$canReadInvoices = isModEnabled('invoice') && $user->hasRight('facture', 'lire');
$cardUrl = DOL_URL_ROOT.'/fichinter/card.php?id='.((int) $object->id);
$service = new FieldServiceInvoiceService($db);
$state = new FieldServiceWorkOrderState($db);
if ($state->fetchByIntervention((int) $object->id) < 0) {
	dol_print_error($db, $state->error);
	exit;
}
$currentStatus = $billingActions->getEffectiveBillingStatus($object, $state);
// Without a billing action the state is not ours to change; links still are.
$canChangeStatus = $billingActions->getBillingAction($object, $currentStatus) !== '';
$statusChoices = array(FieldServiceWorkOrderState::BILLING_INVOICED, FieldServiceWorkOrderState::BILLING_PARTIAL);

/*
 * Actions
 */

if ($action === 'save') {
	$targetStatus = GETPOSTINT('billing_status');
	$changeStatus = $canChangeStatus && $targetStatus !== $currentStatus;

	$error = 0;
	$db->begin();
	if ($changeStatus && !in_array($targetStatus, $statusChoices, true)) {
		$error++;
		setEventMessages($langs->trans('FieldServiceBillingChangeNotAllowed'), null, 'errors');
	}
	if (!$error && $canReadInvoices) {
		if ($service->updateLinks($object, GETPOST('invoices', 'array:int'), GETPOST('shown_linked', 'array:int'), $user) < 0) {
			$error++;
			setEventMessages($langs->trans($service->error), $service->errors, 'errors');
		}
	}
	if (!$error && $changeStatus) {
		if ($state->ensureForIntervention((int) $object->id, $user) < 0 || $state->setBillingStatus($targetStatus, $user) < 0) {
			$error++;
			setEventMessages($state->error, $state->errors, 'errors');
		}
	}

	if (!$error) {
		$db->commit();
		setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
		header('Location: '.($backtopage ?: $cardUrl));
		exit;
	}
	$db->rollback();
}

/*
 * View
 */

$form = new Form($db);
$invoices = array();
if ($canReadInvoices) {
	$invoices = $service->findInvoices($object);
	if ($invoices === false) {
		setEventMessages($service->error, $service->errors, 'errors');
		$invoices = array();
	}
}

llxHeader('', $object->ref.' - '.$langs->trans('FieldServiceInvoices'), '', '', 0, 0, '', '', '', 'mod-fieldservice page-invoice');

print dol_get_fiche_head(fichinter_prepare_head($object), 'card', $langs->trans('InterventionCard'), -1, $object->picto);
$linkback = '<a href="'.$cardUrl.'">'.$langs->trans('FieldServiceBackToWorkOrder').'</a>';
$morehtmlref = '<div class="refidno">'.$object->thirdparty->getNomUrl(1, 'customer').'</div>';
dol_banner_tab($object, 'id', $linkback, 0, 'rowid', 'ref', $morehtmlref);
print dol_get_fiche_end();

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.((int) $object->id).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<input type="hidden" name="backtopage" value="'.dol_escape_htmltag($backtopage).'">';

print load_fiche_titre($langs->trans('FieldServiceInvoices'), '', 'bill');

if (!$canReadInvoices) {
	print info_admin($langs->trans('FieldServiceInvoicesNoPermission'));
} else {
	print '<div class="opacitymedium marginbottomonly">'.$langs->trans('FieldServiceInvoicesHelp').'</div>';

	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<td></td>';
	print '<td>'.$langs->trans('Invoice').'</td>';
	print '<td>'.$langs->trans('RefCustomer').'</td>';
	print '<td class="center">'.$langs->trans('DateInvoice').'</td>';
	print '<td class="center">'.$langs->trans('DatePointOfTax').'</td>';
	print '<td class="right">'.$langs->trans('TotalTTC').'</td>';
	print '<td>'.$langs->trans('FieldServiceInvoiceMatch').'</td>';
	print '</tr>';

	if (!$invoices) {
		print '<tr class="oddeven"><td colspan="7"><span class="opacitymedium">'.$langs->trans('FieldServiceNoInvoices').'</span></td></tr>';
	}

	$posted = $action === 'save' ? GETPOST('invoices', 'array:int') : null;
	$invoiceLink = new Facture($db);
	foreach ($invoices as $invoice) {
		$invoiceLink->id = $invoice['id'];
		$invoiceLink->ref = $invoice['ref'];

		$checked = $invoice['linked'] || $invoice['match'] === FieldServiceInvoiceService::MATCH_STRONG;
		if ($posted !== null) {
			$checked = in_array($invoice['id'], $posted);
		}

		$badge = '';
		if ($invoice['linked']) {
			$badge = dolGetStatus($langs->trans('FieldServiceInvoiceLinked'), '', '', 'status4', 5);
		} elseif ($invoice['match'] === FieldServiceInvoiceService::MATCH_STRONG) {
			$badge = dolGetStatus($langs->trans('FieldServiceInvoiceSuggested'), '', '', 'status1', 5);
		} elseif ($invoice['match'] === FieldServiceInvoiceService::MATCH_POSSIBLE) {
			$badge = dolGetStatus($langs->trans('FieldServiceInvoicePossible'), '', '', 'status0', 5);
		}
		$reasons = array();
		foreach ($invoice['reasons'] as $reason) {
			$reasons[] = dol_escape_htmltag($langs->transnoentities(...$reason));
		}

		$inputId = 'invoice'.$invoice['id'];
		print '<tr class="oddeven">';
		print '<td class="center width25">';
		print '<input type="checkbox" id="'.$inputId.'" name="invoices[]" value="'.$invoice['id'].'"'.($checked ? ' checked' : '').' aria-label="'.dol_escape_htmltag($invoice['ref']).'">';
		if ($invoice['linked']) {
			print '<input type="hidden" name="shown_linked[]" value="'.$invoice['id'].'">';
		}
		print '</td>';
		print '<td class="nowraponall">'.$invoiceLink->getNomUrl(1).'</td>';
		print '<td>'.dol_escape_htmltag($invoice['ref_client']).'</td>';
		print '<td class="center nowraponall">'.dol_print_date($invoice['date'], 'day').'</td>';
		print '<td class="center nowraponall">'.dol_print_date($invoice['date_pointoftax'], 'day').'</td>';
		print '<td class="right nowraponall amount">'.price($invoice['total_ttc'], 0, $langs, 1, -1, -1, $conf->currency).'</td>';
		print '<td>'.$badge.($badge && $reasons ? ' ' : '').'<span class="opacitymedium">'.implode('<br>', $reasons).'</span></td>';
		print '</tr>';
	}
	print '</table>';
	print '</div>';

	if ($service->truncated) {
		print '<div class="opacitymedium">'.$langs->trans('FieldServiceInvoicesTruncated').'</div>';
	}
}

if ($canChangeStatus) {
	$selectedStatus = in_array(GETPOSTINT('billing_status'), $statusChoices, true) ? GETPOSTINT('billing_status') : $currentStatus;
	if (!in_array($selectedStatus, $statusChoices, true)) {
		$selectedStatus = FieldServiceWorkOrderState::BILLING_INVOICED;
	}
	$labels = array(
		FieldServiceWorkOrderState::BILLING_INVOICED => 'FieldServiceBillingInvoiced',
		FieldServiceWorkOrderState::BILLING_PARTIAL => 'FieldServiceBillingPartial',
	);
	print '<br><div>'.$langs->trans('FieldServiceBillingStatus').': ';
	foreach ($statusChoices as $choice) {
		print '<label class="marginleftonly marginrightonly"><input type="radio" name="billing_status" value="'.$choice.'"'.($choice === $selectedStatus ? ' checked' : '').'> '.$langs->trans($labels[$choice]).'</label>';
	}
	print '</div>';
}

print '<div class="center">';
print '<input type="submit" class="button button-save" value="'.$langs->trans('Save').'">';
print '<a class="button button-cancel" href="'.dol_escape_htmltag($backtopage ?: $cardUrl).'">'.$langs->trans('Cancel').'</a>';
print '</div>';
print '</form>';

llxFooter();
$db->close();
