<?php
/* Copyright (C) 2026 Krisztian Vanyolai
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       fieldservice/test/invoice_service_test.php
 * \ingroup    fieldservice
 * \brief      Integration test of the links between work orders and invoices.
 *
 * Needs a scratch Dolibarr with the module enabled. All data is rolled back.
 * Usage: FIELDSERVICE_TEST=1 php test/invoice_service_test.php
 */

if (PHP_SAPI !== 'cli' || !getenv('FIELDSERVICE_TEST')) {
	echo "Set FIELDSERVICE_TEST=1 and run this on a scratch Dolibarr only.\n";
	exit(2);
}

define('NOSESSION', '1');
require __DIR__.'/../../../master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once __DIR__.'/../class/fieldserviceinvoiceservice.class.php';

/**
 * @var DoliDB $db
 * @var User $user
 */
$user->fetch(1);
$user->loadRights();

$failed = 0;
$check = static function ($name, $condition) use (&$failed) {
	echo($condition ? 'ok    ' : 'FAIL  ').$name."\n";
	$failed += $condition ? 0 : 1;
};
$must = static function ($result, $object) {
	if ($result <= 0) {
		throw new RuntimeException(get_class($object).': '.$object->error.' '.implode(', ', (array) $object->errors).' '.$object->db->lasterror());
	}
	return $result;
};
$thirdparty = static function ($name) use ($db, $user, $must) {
	$soc = new Societe($db);
	$soc->name = $name;
	$soc->client = 1;
	$soc->code_client = 'auto';
	$must($soc->create($user), $soc);
	return $soc;
};
$workDay = dol_mktime(12, 0, 0, 6, 10, 2026);
$workOrder = static function ($soc, $refClient = '') use ($db, $user, $must, $workDay) {
	$fichinter = new Fichinter($db);
	$fichinter->socid = $soc->id;
	$fichinter->fk_project = 0;
	$fichinter->description = 'test';
	$fichinter->ref_client = $refClient;
	$must($fichinter->create($user), $fichinter);
	$must($fichinter->addline($user, $fichinter->id, 'work', $workDay, 3600), $fichinter);
	$must($fichinter->setValid($user), $fichinter);
	$must($fichinter->fetch($fichinter->id), $fichinter);
	return $fichinter;
};
$invoice = static function ($soc, $day, $text = 'service', $type = Facture::TYPE_STANDARD, $productId = 0, $source = 0, $validate = true) use ($db, $user, $must) {
	$facture = new Facture($db);
	$facture->socid = $soc->id;
	$facture->type = $type;
	$facture->date = $day;
	if ($source) {
		$facture->fk_facture_source = $source;
	}
	$must($facture->create($user), $facture);
	$sign = $type === Facture::TYPE_CREDIT_NOTE ? -1 : 1;
	$must($facture->addline($text, $sign * 1000, 1, 27, 0, 0, $productId), $facture);
	if ($validate) {
		$must($facture->validate($user), $facture);
	}
	return $facture;
};

$db->begin();
try {
	$service = new FieldServiceInvoiceService($db);
	$soc = $thirdparty('FS test A');
	$other = $thirdparty('FS test B');

	$wo = $workOrder($soc, 'PO-7788');
	$check('no invoice, no result', $service->findInvoices($wo) === array());

	$before = $invoice($soc, dol_time_plus_duree($workDay, -20, 'd'));
	$draft = $invoice($soc, $workDay, 'draft '.$wo->ref, Facture::TYPE_STANDARD, 0, 0, false);
	$foreign = $invoice($other, $workDay, $wo->ref);
	$only = $invoice($soc, dol_time_plus_duree($workDay, 3, 'd'));
	$found = $service->findInvoices($wo);
	$check('only validated invoices of the customer', array_diff(array_keys($found), array($before->id, $only->id)) === array() && count($found) === 2);
	$check('single invoice after the work is possible', $found[$only->id]['match'] === FieldServiceInvoiceService::MATCH_POSSIBLE);
	$check('invoice before the work is no match', $found[$before->id]['match'] === FieldServiceInvoiceService::MATCH_NONE);

	$byRef = $invoice($soc, dol_time_plus_duree($workDay, 5, 'd'), 'Work sheet: '.$wo->ref.'.');
	$byPo = $invoice($soc, dol_time_plus_duree($workDay, 6, 'd'), 'order po-7788');
	$near = $invoice($soc, dol_time_plus_duree($workDay, 6, 'd'), 'order PO-77881 '.$wo->ref.'9');
	$found = $service->findInvoices($wo);
	$check('work order reference is a strong match', $found[$byRef->id]['match'] === FieldServiceInvoiceService::MATCH_STRONG);
	$check('customer reference is a strong match', $found[$byPo->id]['match'] === FieldServiceInvoiceService::MATCH_STRONG);
	$check('a longer number is not a match', $found[$near->id]['match'] === FieldServiceInvoiceService::MATCH_NONE);
	$check('several invoices after the work: date alone is no match', $found[$only->id]['match'] === FieldServiceInvoiceService::MATCH_NONE);

	$plain = $workOrder($soc, 'service');
	$found = $service->findInvoices($plain);
	$check('a customer reference without digits is ignored', $found[$only->id]['match'] === FieldServiceInvoiceService::MATCH_NONE);

	$order = new Commande($db);
	$order->socid = $soc->id;
	$order->date = $workDay;
	$must($order->create($user), $order);
	$must($wo->add_object_linked('commande', $order->id), $wo);
	$byOrder = $invoice($soc, dol_time_plus_duree($workDay, 90, 'd'));
	$must($byOrder->add_object_linked('commande', $order->id), $byOrder);
	$found = $service->findInvoices($wo);
	$check('same order is a strong match, whenever invoiced', $found[$byOrder->id]['match'] === FieldServiceInvoiceService::MATCH_STRONG);

	$product = new Product($db);
	$product->ref = 'FSTESTCAM';
	$product->label = 'camera';
	$product->status = 1;
	$must($product->create($user), $product);
	$must($db->query('INSERT INTO '.$db->prefix().'fieldservice_material (fk_fichinter, fk_product, fk_entrepot, qty, date_creation) VALUES ('.((int) $plain->id).', '.((int) $product->id).", 1, 1, '".$db->idate($workDay)."')") ? 1 : 0, $wo);
	$byProduct = $invoice($soc, dol_time_plus_duree($workDay, 7, 'd'), 'camera', Facture::TYPE_STANDARD, $product->id);
	$byProductText = $invoice($soc, dol_time_plus_duree($workDay, 7, 'd'), 'FSTESTCAM camera');
	$found = $service->findInvoices($plain);
	$check('same product is possible', $found[$byProduct->id]['match'] === FieldServiceInvoiceService::MATCH_POSSIBLE);
	$check('product reference in the text is possible', $found[$byProductText->id]['match'] === FieldServiceInvoiceService::MATCH_POSSIBLE);

	$invoice($soc, dol_time_plus_duree($workDay, 8, 'd'), 'credit', Facture::TYPE_CREDIT_NOTE, 0, $byPo->id);
	$found = $service->findInvoices($wo);
	$check('credited invoice is not suggested', $found[$byPo->id]['match'] === FieldServiceInvoiceService::MATCH_NONE);

	$check('link two invoices', $service->updateLinks($wo, array($byRef->id, $only->id), array(), $user) === 1);
	$check('both are linked', count($service->getLinks($wo->id)) === 2);
	$check('saving again changes nothing', $service->updateLinks($wo, array($byRef->id, $only->id), array($byRef->id, $only->id), $user) === 1 && count($service->getLinks($wo->id)) === 2);
	$byRef->fetchObjectLinked();
	$check('core sees the link from the invoice', in_array($wo->id, $byRef->linkedObjectsIds['fichinter'] ?? array()));
	$found = $service->findInvoices($wo);
	$check('linked invoices come first', array_keys(array_slice($found, 0, 2, true)) == array($byRef->id, $only->id) || array_keys(array_slice($found, 0, 2, true)) == array($only->id, $byRef->id));

	$check('a link the user did not see is kept', $service->updateLinks($wo, array($byRef->id), array($byRef->id), $user) === 1 && count($service->getLinks($wo->id)) === 2);
	$check('deselected invoice is unlinked', $service->updateLinks($wo, array($byRef->id), array($byRef->id, $only->id), $user) === 1 && array_keys($service->getLinks($wo->id)) == array($byRef->id));
	$check('invoice of another customer is refused', $service->updateLinks($wo, array($byRef->id, $foreign->id), array($byRef->id), $user) === -1 && $service->error === 'FieldServiceInvoiceNotSelectable');
	$check('draft invoice is refused', $service->updateLinks($wo, array($byRef->id, $draft->id), array($byRef->id), $user) === -1);

	$must($wo->add_object_linked('facture', $only->id), $wo);
	$check('link in the other direction is recognised', count($service->getLinks($wo->id)) === 2);
	$check('and can be removed', $service->updateLinks($wo, array($byRef->id), array($byRef->id, $only->id), $user) === 1 && count($service->getLinks($wo->id)) === 1);

	$found = $service->findInvoices($wo, 2);
	$check('limit is reported and keeps the linked invoice', $service->truncated && isset($found[$byRef->id]));
} catch (Throwable $e) {
	$failed++;
	echo 'ERROR '.$e->getMessage().' at line '.$e->getLine()."\n";
}
$db->rollback();

echo $failed ? $failed." failed\n" : "all passed\n";
exit($failed ? 1 : 0);
