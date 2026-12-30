<?php
/* Copyright (C) 2026 Krisztian Vanyolai
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       fieldservice/billing.php
 * \ingroup    fieldservice
 * \brief      Completed Field Service work orders waiting for invoicing.
 */

require '../../main.inc.php';
require_once DOL_DOCUMENT_ROOT.'/fichinter/class/fichinter.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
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

if (!$user->hasRight('fieldservice', 'materials', 'read')) {
	accessforbidden();
}

// "unlinked" lists work orders already classified as invoiced without a linked invoice.
$unlinkedView = GETPOST('view', 'aZ09') === 'unlinked';
$limit = GETPOSTINT('limit') > 0 ? GETPOSTINT('limit') : (int) $conf->liste_limit;
$page = max(0, GETPOSTINT('page'));
$canReadInvoices = isModEnabled('invoice') && $user->hasRight('facture', 'lire');
$billingActions = new ActionsFieldService($db);
$canLink = $canReadInvoices && $billingActions->canClassifyBilling($user);
$titleKey = $unlinkedView ? 'FieldServiceBilledWithoutInvoice' : 'FieldServiceBillingQueue';
$selfUrl = dol_buildpath('/fieldservice/billing.php', 1);

llxHeader('', $langs->trans($titleKey), '', '', 0, 0, '', '', '', 'mod-fieldservice page-billing');

$head = array(
	array($selfUrl, $langs->trans('FieldServiceBillingQueue'), 'queue'),
	array($selfUrl.'?view=unlinked', $langs->trans('FieldServiceBilledWithoutInvoice'), 'unlinked'),
);
print dol_get_fiche_head($head, $unlinkedView ? 'unlinked' : 'queue', $langs->trans('ModuleFieldServiceName'), -1, 'bill');

print '<div class="opacitymedium marginbottomonly">'.$langs->trans($titleKey.'Help').'</div>';

$fichinterProbe = new Fichinter($db);
$hasCoreBilled = isset($fichinterProbe->fields['facture']) && property_exists($fichinterProbe, 'billed');

$sql = 'SELECT f.rowid, f.ref, f.ref_client, f.fk_statut, f.datet,';
if ($hasCoreBilled) {
	$sql .= ' f.facture as billed,';
}
$sql .= ' s.rowid as socid, s.nom as company_name,';
$sql .= ' fswo.billing_status, fswo.date_billing_ready';
$sql .= ' FROM '.$db->prefix().'fichinter as f';
$sql .= ' INNER JOIN '.$db->prefix().'societe as s ON s.rowid = f.fk_soc';
$sql .= ' LEFT JOIN '.$db->prefix().'fieldservice_workorder as fswo';
$sql .= ' ON fswo.fk_fichinter = f.rowid AND fswo.entity = f.entity';
$sql .= ' WHERE f.entity IN ('.getEntity('intervention').')';
if ($unlinkedView) {
	$sql .= ' AND (fswo.billing_status = '.FieldServiceWorkOrderState::BILLING_INVOICED;
	$sql .= ' OR f.fk_statut = '.Fichinter::STATUS_BILLED;
	if ($hasCoreBilled) {
		$sql .= ' OR f.facture = 1';
	}
	$sql .= ')';
	$sql .= ' AND NOT EXISTS (SELECT 1 FROM '.$db->prefix().'element_element as ee INNER JOIN '.$db->prefix().'facture as i ON i.rowid = ee.fk_target';
	$sql .= " WHERE ee.sourcetype = 'fichinter' AND ee.targettype = 'facture' AND ee.fk_source = f.rowid)";
	$sql .= ' AND NOT EXISTS (SELECT 1 FROM '.$db->prefix().'element_element as ee INNER JOIN '.$db->prefix().'facture as i ON i.rowid = ee.fk_source';
	$sql .= " WHERE ee.sourcetype = 'facture' AND ee.targettype = 'fichinter' AND ee.fk_target = f.rowid)";
	$sql .= ' ORDER BY COALESCE(fswo.date_billed, f.datet, f.tms) DESC, f.rowid DESC';
} else {
	$sql .= ' AND f.fk_statut = '.Fichinter::STATUS_CLOSED;
	if ($hasCoreBilled) {
		$sql .= ' AND f.facture = 0';
	}
	$sql .= ' AND (fswo.billing_status IS NULL';
	$sql .= ' OR fswo.billing_status IN ('.FieldServiceWorkOrderState::BILLING_OPEN.','.FieldServiceWorkOrderState::BILLING_PENDING.','.FieldServiceWorkOrderState::BILLING_PARTIAL.'))';
	$sql .= ' ORDER BY COALESCE(fswo.date_billing_ready, f.datet, f.tms) ASC, f.rowid ASC';
}
$sql .= $db->plimit($limit + 1, $limit * $page);

$resql = $db->query($sql);
if (!$resql) {
	dol_print_error($db);
	llxFooter();
	$db->close();
	exit;
}

$num = $db->num_rows($resql);
if ($page > 0 || $num > $limit) {
	print_barre_liste('', $page, $_SERVER['PHP_SELF'], $unlinkedView ? '&view=unlinked' : '', '', '', '', $num, '', '', 0, '', '', $limit, 0, 0, 1);
}

$invoiceService = new FieldServiceInvoiceService($db);
$invoiceLink = new Facture($db);
$backUrl = $selfUrl.'?page='.$page.($unlinkedView ? '&view=unlinked' : '');
$columns = 5 + ($canReadInvoices ? 1 : 0);

print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('Ref').'</td>';
print '<td>'.$langs->trans('ThirdParty').'</td>';
print '<td>'.$langs->trans('RefCustomer').'</td>';
print '<td>'.$langs->trans('FieldServiceWorkCompleted').'</td>';
print '<td>'.$langs->trans('FieldServiceBillingStatus').'</td>';
if ($canReadInvoices) {
	print '<td>'.$langs->trans('Invoice').'</td>';
}
print '</tr>';

if (!$num) {
	print '<tr class="oddeven"><td colspan="'.$columns.'"><span class="opacitymedium">'.$langs->trans('None').'</span></td></tr>';
}

for ($i = 0; $i < min($num, $limit); $i++) {
	$obj = $db->fetch_object($resql);
	$intervention = new Fichinter($db);
	$intervention->id = (int) $obj->rowid;
	$intervention->ref = $obj->ref;

	$thirdparty = new Societe($db);
	$thirdparty->id = (int) $obj->socid;
	$thirdparty->name = $obj->company_name;

	$billingStatus = $obj->billing_status === null
		? FieldServiceWorkOrderState::BILLING_PENDING
		: (int) $obj->billing_status;
	if ($billingStatus === FieldServiceWorkOrderState::BILLING_OPEN) {
		$billingStatus = FieldServiceWorkOrderState::BILLING_PENDING;
	}

	if ($unlinkedView) {
		$label = $langs->trans('FieldServiceBillingInvoiced');
		$statusHtml = dolGetStatus($label, $label, '', 'status6', 2);
	} elseif ($billingStatus === FieldServiceWorkOrderState::BILLING_PARTIAL) {
		$label = $langs->trans('FieldServiceBillingPartial');
		$statusHtml = dolGetStatus($label, $label, '', 'status3', 2);
	} else {
		$label = $langs->trans('FieldServiceBillingPending');
		$statusHtml = dolGetStatus($label, $label, '', 'status1', 2);
	}

	print '<tr class="oddeven">';
	print '<td><a href="'.DOL_URL_ROOT.'/fichinter/card.php?id='.$intervention->id.'">'.img_object('', 'intervention', 'class="pictofixedwidth"').dol_escape_htmltag($intervention->ref).'</a></td>';
	print '<td><a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.$thirdparty->id.'">'.dol_escape_htmltag($thirdparty->name).'</a></td>';
	print '<td>'.dol_escape_htmltag((string) $obj->ref_client).'</td>';
	print '<td>'.(!empty($obj->datet) ? dol_print_date($db->jdate($obj->datet), 'day') : '').'</td>';
	print '<td>'.$statusHtml.'</td>';
	if ($canReadInvoices) {
		$intervention->fetch($intervention->id);
		$invoices = $invoiceService->findInvoices($intervention);
		if ($invoices === false) {
			dol_print_error($db, $invoiceService->error);
			$invoices = array();
		}
		$cell = array();
		$suggested = null;
		foreach ($invoices as $invoice) {
			if ($invoice['linked']) {
				$invoiceLink->id = $invoice['id'];
				$invoiceLink->ref = $invoice['ref'];
				$cell[] = $invoiceLink->getNomUrl(1);
			} elseif ($suggested === null && $invoice['match'] > FieldServiceInvoiceService::MATCH_NONE) {
				$suggested = $invoice;
			}
		}
		if (!$cell && $suggested !== null) {
			$invoiceLink->id = $suggested['id'];
			$invoiceLink->ref = $suggested['ref'];
			$labelKey = $suggested['match'] === FieldServiceInvoiceService::MATCH_STRONG ? 'FieldServiceInvoiceSuggested' : 'FieldServiceInvoicePossible';
			$cell[] = '<span class="opacitymedium">'.$langs->trans($labelKey).':</span> '.$invoiceLink->getNomUrl(1);
		}
		if ($canLink) {
			$url = dol_buildpath('/fieldservice/invoice.php', 1).'?id='.$intervention->id.'&backtopage='.urlencode($backUrl);
			$cell[] = '<a href="'.dol_escape_htmltag($url).'">'.$langs->trans($unlinkedView ? 'FieldServiceLinkInvoice' : 'FieldServiceClassifyBilled').'</a>';
		}
		print '<td>'.implode(' &nbsp; ', $cell).'</td>';
	}
	print '</tr>';
}

print '</table>';
print '</div>';

print dol_get_fiche_end();

$db->free($resql);
llxFooter();
$db->close();
