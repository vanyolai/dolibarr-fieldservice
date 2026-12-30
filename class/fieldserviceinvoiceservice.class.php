<?php
/* Copyright (C) 2026 Krisztian Vanyolai
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       fieldservice/class/fieldserviceinvoiceservice.class.php
 * \ingroup    fieldservice
 * \brief      Links between work orders and customer invoices.
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT.'/fichinter/class/fichinter.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

/**
 * Find and link the customer invoices of a work order.
 *
 * Links are native Dolibarr object links, in the direction core uses when an
 * invoice is created from an Intervention: the Intervention is the source and
 * the invoice the target. A work order can have many invoices and an invoice
 * many work orders.
 *
 * Suggestions never link anything by themselves.
 */
class FieldServiceInvoiceService
{
	public const MATCH_NONE = 0;
	/** The date or the products fit, but nothing names the work order. */
	public const MATCH_POSSIBLE = 1;
	/** Same order or shipment, or the invoice text holds a reference. */
	public const MATCH_STRONG = 2;

	/** Longest usual delay between the end of the work and its invoice, in days */
	private const INVOICE_DELAY_DAYS = 45;

	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var string[] */
	public $errors = array();
	/** @var bool Whether findInvoices() left out older invoices */
	public $truncated = false;

	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * Return the existing invoices linked to a work order, in either direction.
	 *
	 * @param int $fichinterId Intervention id
	 * @return array<int,int[]>|false Invoice id => ids of the element_element rows
	 */
	public function getLinks($fichinterId)
	{
		$prefix = $this->db->prefix();
		$sql = 'SELECT ee.rowid, f.rowid as invoice_id FROM '.$prefix.'element_element as ee';
		$sql .= ' INNER JOIN '.$prefix.'facture as f ON f.rowid = ee.fk_target';
		$sql .= " WHERE ee.sourcetype = 'fichinter' AND ee.targettype = 'facture' AND ee.fk_source = ".((int) $fichinterId);
		$sql .= ' UNION ALL';
		$sql .= ' SELECT ee.rowid, f.rowid as invoice_id FROM '.$prefix.'element_element as ee';
		$sql .= ' INNER JOIN '.$prefix.'facture as f ON f.rowid = ee.fk_source';
		$sql .= " WHERE ee.sourcetype = 'facture' AND ee.targettype = 'fichinter' AND ee.fk_target = ".((int) $fichinterId);

		$rows = $this->fetchRows($sql);
		if ($rows === false) {
			return false;
		}

		$links = array();
		foreach ($rows as $row) {
			$links[(int) $row->invoice_id][] = (int) $row->rowid;
		}

		return $links;
	}

	/**
	 * Return the linked and the selectable invoices of a work order, best match first.
	 *
	 * Selectable are the validated invoices of the customer, except credit notes
	 * and abandoned invoices.
	 *
	 * @param Fichinter $workOrder Intervention
	 * @param int $limit Maximum number of selectable invoices
	 * @return array<int,array{id:int,ref:string,ref_client:string,date:int|string,date_pointoftax:int|string,total_ttc:float,linked:bool,match:int,reasons:array<int,array<int,string>>}>|false
	 */
	public function findInvoices(Fichinter $workOrder, $limit = 200)
	{
		$this->truncated = false;

		$links = $this->getLinks((int) $workOrder->id);
		if ($links === false) {
			return false;
		}

		$columns = 'SELECT f.rowid, f.ref, f.ref_client, f.datef, f.date_pointoftax, f.total_ttc, f.note_public';
		$columns .= ' FROM '.$this->db->prefix().'facture as f';

		$rows = $this->fetchRows($columns.' WHERE '.$this->selectableSql($workOrder)
			.' ORDER BY COALESCE(f.date_pointoftax, f.datef) DESC, f.rowid DESC'
			.$this->db->plimit($limit + 1));
		if ($rows === false) {
			return false;
		}
		if (count($rows) > $limit) {
			$this->truncated = true;
			array_pop($rows);
		}

		$found = array();
		foreach ($rows as $row) {
			$found[(int) $row->rowid] = $row;
		}
		// A linked invoice is listed even when it could not be selected any more.
		$missing = array_diff(array_keys($links), array_keys($found));
		if ($missing) {
			$rows = $this->fetchRows($columns.' WHERE f.rowid IN ('.$this->idList($missing).')');
			if ($rows === false) {
				return false;
			}
			foreach ($rows as $row) {
				$found[(int) $row->rowid] = $row;
			}
		}
		if (!$found) {
			return array();
		}

		$evidence = $this->collectEvidence($workOrder, $found);
		if ($evidence === false) {
			return false;
		}

		$invoices = array();
		foreach ($found as $invoiceId => $row) {
			$invoices[$invoiceId] = array(
				'id' => $invoiceId,
				'ref' => (string) $row->ref,
				'ref_client' => (string) $row->ref_client,
				'date' => $this->db->jdate($row->datef),
				'date_pointoftax' => $this->db->jdate($row->date_pointoftax),
				'total_ttc' => (float) $row->total_ttc,
				'linked' => isset($links[$invoiceId]),
				'match' => $evidence[$invoiceId]['match'],
				'reasons' => $evidence[$invoiceId]['reasons'],
			);
		}

		uasort($invoices, static function ($a, $b) {
			return array($b['linked'], $b['match'], $b['date_pointoftax'] ?: $b['date'], $b['id'])
				<=> array($a['linked'], $a['match'], $a['date_pointoftax'] ?: $a['date'], $a['id']);
		});

		return $invoices;
	}

	/**
	 * Link the selected invoices to a work order and unlink the deselected ones.
	 *
	 * The caller owns the transaction.
	 *
	 * @param Fichinter $workOrder Intervention
	 * @param int[] $selectedIds Invoices to be linked
	 * @param int[] $shownLinkedIds Invoices that the user saw as linked; no other link is removed
	 * @param User $user Acting user
	 * @return int<-1,1>
	 */
	public function updateLinks(Fichinter $workOrder, array $selectedIds, array $shownLinkedIds, User $user)
	{
		$links = $this->getLinks((int) $workOrder->id);
		if ($links === false) {
			return -1;
		}

		$selectedIds = array_unique(array_map('intval', $selectedIds));
		$newIds = array_diff($selectedIds, array_keys($links));
		if ($newIds) {
			$sql = 'SELECT f.rowid FROM '.$this->db->prefix().'facture as f';
			$sql .= ' WHERE '.$this->selectableSql($workOrder).' AND f.rowid IN ('.$this->idList($newIds).')';
			$rows = $this->fetchRows($sql);
			if ($rows === false) {
				return -1;
			}
			if (count($rows) !== count($newIds)) {
				$this->error = 'FieldServiceInvoiceNotSelectable';
				return -1;
			}
		}

		foreach ($newIds as $invoiceId) {
			$invoice = new Facture($this->db);
			if ($invoice->fetch($invoiceId) <= 0 || $invoice->add_object_linked($workOrder->element, (int) $workOrder->id, $user) <= 0) {
				return $this->failFrom($invoice);
			}
		}

		foreach (array_diff(array_map('intval', $shownLinkedIds), $selectedIds) as $invoiceId) {
			foreach ($links[$invoiceId] ?? array() as $linkId) {
				if ($workOrder->deleteObjectLinked(null, '', null, '', $linkId, $user) <= 0) {
					return $this->failFrom($workOrder);
				}
			}
		}
		$workOrder->clearObjectLinkedCache();

		return 1;
	}

	/**
	 * Judge how well each invoice fits a work order.
	 *
	 * @param Fichinter $workOrder Intervention
	 * @param array<int,stdClass> $invoices Invoice rows by id
	 * @return array<int,array{match:int,reasons:array<int,array<int,string>>}>|false Reasons are a language key and its parameters
	 */
	private function collectEvidence(Fichinter $workOrder, array $invoices)
	{
		$prefix = $this->db->prefix();
		$workOrderId = (int) $workOrder->id;
		$invoiceList = $this->idList(array_keys($invoices));

		$orders = $this->fetchRows('SELECT c.rowid, c.ref, c.ref_client FROM '.$prefix.'commande as c'
			.' INNER JOIN '.$prefix.'element_element as ee ON'
			." (ee.sourcetype = 'commande' AND ee.fk_source = c.rowid AND ee.targettype = 'fichinter' AND ee.fk_target = ".$workOrderId.')'
			." OR (ee.targettype = 'commande' AND ee.fk_target = c.rowid AND ee.sourcetype = 'fichinter' AND ee.fk_source = ".$workOrderId.')');
		$shipments = $this->fetchRows('SELECT e.rowid, e.ref FROM '.$prefix.'expedition as e'
			.' INNER JOIN '.$prefix.'fieldservice_workorder_shipment as ws ON ws.fk_expedition = e.rowid'
			.' WHERE ws.fk_fichinter = '.$workOrderId);
		$products = $this->fetchRows('SELECT DISTINCT p.rowid, p.ref FROM '.$prefix.'product as p'
			.' INNER JOIN '.$prefix.'fieldservice_material as m ON m.fk_product = p.rowid'
			.' WHERE m.fk_fichinter = '.$workOrderId);
		$lines = $this->fetchRows('SELECT fk_facture, fk_product, label, description FROM '.$prefix.'facturedet'
			.' WHERE fk_facture IN ('.$invoiceList.')');
		$origins = $this->fetchRows("SELECT fk_target as invoice_id, sourcetype as type, fk_source as id FROM ".$prefix."element_element"
			." WHERE targettype = 'facture' AND sourcetype IN ('commande', 'shipping', 'fichinter') AND fk_target IN (".$invoiceList.')'
			." UNION ALL SELECT fk_source as invoice_id, targettype as type, fk_target as id FROM ".$prefix."element_element"
			." WHERE sourcetype = 'facture' AND targettype IN ('commande', 'shipping', 'fichinter') AND fk_source IN (".$invoiceList.')');
		$credited = $this->fetchRows('SELECT DISTINCT fk_facture_source as invoice_id FROM '.$prefix.'facture'
			.' WHERE type = '.Facture::TYPE_CREDIT_NOTE.' AND fk_statut > '.Facture::STATUS_DRAFT.' AND fk_facture_source IN ('.$invoiceList.')');
		if (in_array(false, array($orders, $shipments, $products, $lines, $origins, $credited), true)) {
			return false;
		}

		$originRefs = array('commande' => array(), 'shipping' => array());
		$references = array($workOrder->ref);
		$customerReferences = array((string) $workOrder->ref_client);
		foreach ($orders as $order) {
			$originRefs['commande'][(int) $order->rowid] = $order->ref;
			$references[] = $order->ref;
			$customerReferences[] = (string) $order->ref_client;
		}
		foreach ($shipments as $shipment) {
			$originRefs['shipping'][(int) $shipment->rowid] = $shipment->ref;
			$references[] = $shipment->ref;
		}
		// A customer reference can be a plain word, which would match by chance.
		foreach ($customerReferences as $reference) {
			$reference = trim($reference);
			if (dol_strlen($reference) >= 4 && preg_match('/\d/', $reference)) {
				$references[] = $reference;
			}
		}
		$references = array_unique($references);

		$texts = array();
		$lineProducts = array();
		foreach ($invoices as $invoiceId => $row) {
			$texts[$invoiceId] = $row->ref_client."\n".$row->note_public;
			$lineProducts[$invoiceId] = array();
		}
		foreach ($lines as $line) {
			$texts[(int) $line->fk_facture] .= "\n".$line->label."\n".$line->description;
			$lineProducts[(int) $line->fk_facture][(int) $line->fk_product] = true;
		}

		$sameOrigins = array();
		$linkedElsewhere = array();
		foreach ($origins as $origin) {
			$invoiceId = (int) $origin->invoice_id;
			if ($origin->type === 'fichinter') {
				if ((int) $origin->id !== $workOrderId) {
					$linkedElsewhere[$invoiceId] = true;
				}
			} elseif (isset($originRefs[$origin->type][(int) $origin->id])) {
				$sameOrigins[$invoiceId][] = $originRefs[$origin->type][(int) $origin->id];
			}
		}
		$creditedIds = array();
		foreach ($credited as $row) {
			$creditedIds[(int) $row->invoice_id] = true;
		}

		$workStart = dol_get_first_hour((int) ($workOrder->dateo ?: $workOrder->datec));
		$workEnd = (int) ($workOrder->datee ?: ($workOrder->datet ?: $workStart));
		$lastDate = dol_time_plus_duree($workEnd, self::INVOICE_DELAY_DAYS, 'd');

		$evidence = array();
		$free = array();
		foreach ($invoices as $invoiceId => $row) {
			$reasons = array();
			$match = self::MATCH_NONE;
			$isFree = !isset($linkedElsewhere[$invoiceId]) && !isset($creditedIds[$invoiceId]);

			foreach (array_unique($sameOrigins[$invoiceId] ?? array()) as $ref) {
				$reasons[] = array('FieldServiceInvoiceMatchOrigin', $ref);
				$match = self::MATCH_STRONG;
			}
			foreach ($references as $reference) {
				if ($this->textContains($texts[$invoiceId], $reference)) {
					$reasons[] = array('FieldServiceInvoiceMatchReference', $reference);
					$match = self::MATCH_STRONG;
				}
			}

			$date = $this->db->jdate($row->date_pointoftax ?: $row->datef);
			$inPeriod = $date >= $workStart && $date <= $lastDate;
			if ($inPeriod && $isFree) {
				$free[] = $invoiceId;
			}
			if ($inPeriod && $products) {
				$common = 0;
				foreach ($products as $product) {
					if (isset($lineProducts[$invoiceId][(int) $product->rowid]) || $this->textContains($texts[$invoiceId], $product->ref)) {
						$common++;
					}
				}
				if ($common > 0) {
					$reasons[] = array('FieldServiceInvoiceMatchProducts', (string) $common, (string) count($products));
					if ($isFree && $common === count($products)) {
						$match = max($match, self::MATCH_POSSIBLE);
					}
				}
			}

			if (isset($linkedElsewhere[$invoiceId])) {
				$reasons[] = array('FieldServiceInvoiceLinkedElsewhere');
			}
			if (isset($creditedIds[$invoiceId])) {
				$reasons[] = array('FieldServiceInvoiceHasCreditNote');
				$match = self::MATCH_NONE;
			}
			$evidence[$invoiceId] = array('match' => $match, 'reasons' => $reasons);
		}

		if (count($free) === 1) {
			$invoiceId = $free[0];
			$evidence[$invoiceId]['match'] = max($evidence[$invoiceId]['match'], self::MATCH_POSSIBLE);
			$evidence[$invoiceId]['reasons'][] = array('FieldServiceInvoiceMatchOnlyOne');
		}

		return $evidence;
	}

	/**
	 * SQL condition of the invoices that can be linked to a work order.
	 *
	 * @param Fichinter $workOrder Intervention
	 * @return string
	 */
	private function selectableSql(Fichinter $workOrder)
	{
		$types = array(Facture::TYPE_STANDARD, Facture::TYPE_REPLACEMENT, Facture::TYPE_DEPOSIT, Facture::TYPE_SITUATION);

		return 'f.entity IN ('.getEntity('invoice').')'
			.' AND f.fk_soc = '.((int) $workOrder->socid)
			.' AND f.type IN ('.implode(',', $types).')'
			.' AND f.fk_statut IN ('.Facture::STATUS_VALIDATED.','.Facture::STATUS_CLOSED.')';
	}

	/**
	 * Tell whether a text holds a reference as a whole word.
	 *
	 * @param string $text Text
	 * @param string $reference Reference
	 * @return bool
	 */
	private function textContains($text, $reference)
	{
		$reference = trim((string) $reference);
		if ($reference === '') {
			return false;
		}

		return (bool) preg_match('/(?<![\p{L}\p{N}])'.preg_quote($reference, '/').'(?![\p{L}\p{N}])/iu', $text);
	}

	/**
	 * Build a safe id list for an SQL IN condition.
	 *
	 * @param array<int|string> $ids Ids
	 * @return string
	 */
	private function idList(array $ids)
	{
		return implode(',', array_map('intval', $ids));
	}

	/**
	 * Run a query and return its rows.
	 *
	 * @param string $sql Query
	 * @return stdClass[]|false
	 */
	private function fetchRows($sql)
	{
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return false;
		}
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = $obj;
		}
		$this->db->free($resql);

		return $rows;
	}

	/**
	 * Take over the error of an object.
	 *
	 * @param CommonObject $object Failed object
	 * @return int<-1,-1>
	 */
	private function failFrom($object)
	{
		$this->error = $object->error ?: $this->db->lasterror();
		$this->errors = $object->errors;

		return -1;
	}
}
