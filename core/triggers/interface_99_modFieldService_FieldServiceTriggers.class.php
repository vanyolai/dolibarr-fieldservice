<?php
/* Copyright (C) 2026 Krisztian Vanyolai
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       fieldservice/core/triggers/interface_99_modFieldService_FieldServiceTriggers.class.php
 * \ingroup    fieldservice
 * \brief      Field Service lifecycle triggers.
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';
require_once dol_buildpath('/fieldservice/class/fieldserviceworkorderstate.class.php');
require_once dol_buildpath('/fieldservice/class/fieldserviceshipmentservice.class.php');

/**
 * Field Service triggers.
 */
class InterfaceFieldServiceTriggers extends DolibarrTriggers
{
	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		parent::__construct($db);
		$this->family = 'technic';
		$this->description = 'Field Service lifecycle triggers';
		$this->version = self::VERSIONS['dev'];
		$this->picto = 'tools';
	}

	/**
	 * Run trigger.
	 *
	 * @param string $action Trigger code
	 * @param CommonObject $object Trigger object
	 * @param User $user Acting user
	 * @param Translate $langs Translation handler
	 * @param Conf $conf Configuration
	 * @return int<-1,1>
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('fieldservice')) {
			return 0;
		}

		if ($action === 'FICHINTER_CLOSE') {
			$result = $this->onInterventionClose($object, $user);
			if ($result < 0) {
				$this->showCloseFailure($langs);
			}
			return $result;
		}

		if ($action === 'FICHINTER_CLASSIFY_BILLED') {
			return $this->onBillingClassification($object, $user, true);
		}

		if ($action === 'FICHINTER_CLASSIFY_UNBILLED') {
			return $this->onBillingClassification($object, $user, false);
		}

		if (in_array($action, array('LINESHIPPING_INSERT', 'LINESHIPPING_MODIFY', 'LINESHIPPING_DELETE'), true)) {
			$shipmentService = new FieldServiceShipmentService($this->db);
			$shipmentId = !empty($object->fk_expedition) ? (int) $object->fk_expedition : 0;
			if ($shipmentId > 0) {
				$mapped = $shipmentService->isMappedShipment($shipmentId);
			} else {
				$mapped = $shipmentService->isLineOnMappedShipment((int) $object->id);
			}
			if ($mapped < 0) {
				$this->error = $shipmentService->error;
				$this->errors = $shipmentService->errors;
				return -1;
			}
			if ($mapped > 0) {
				$this->error = 'FieldServiceShipmentLineProtected';
				return -1;
			}
		}

		if ($action === 'EXPEDITIONLINEBATCH_CREATE') {
			$shipmentService = new FieldServiceShipmentService($this->db);
			$mapped = $shipmentService->isLineOnMappedShipment((int) $object->fk_expeditiondet);
			if ($mapped < 0) {
				$this->error = $shipmentService->error;
				$this->errors = $shipmentService->errors;
				return -1;
			}
			if ($mapped > 0) {
				$this->error = 'FieldServiceShipmentLineProtected';
				return -1;
			}
		}

		if ($action === 'SHIPPING_DELETE') {
			$shipmentService = new FieldServiceShipmentService($this->db);
			$mapped = $shipmentService->isMappedShipment((int) $object->id);
			if ($mapped < 0) {
				$this->error = $shipmentService->error;
				$this->errors = $shipmentService->errors;
				return -1;
			}
			if ($mapped === 0) {
				return 0;
			}

			// A finalized Field Service Shipment is part of the audit trail and may
			// already have produced stock movements. Deleting it would orphan that
			// history in core Dolibarr, so only draft mapped Shipments may be deleted.
			if ((int) $object->status !== Expedition::STATUS_DRAFT) {
				$this->error = 'FieldServiceFinalizedShipmentDeleteBlocked';
				return -1;
			}

			$result = $shipmentService->cleanupShipmentMappings((int) $object->id, $user);
			if ($result < 0) {
				$this->error = $shipmentService->error;
				$this->errors = $shipmentService->errors;
				return -1;
			}
			return 1;
		}

		return 0;
	}

	/**
	 * Tell the user why the work order stays open.
	 *
	 * The core Intervention card only shows $object->error, while trigger errors
	 * are returned in $object->errors, so the page would reload without a message.
	 *
	 * @param Translate $langs Translation handler
	 * @return void
	 */
	private function showCloseFailure(Translate $langs)
	{
		$langs->loadLangs(array('errors', 'stocks', 'sendings', 'fieldservice@fieldservice'));

		$details = array_values(array_filter(array_map('strval', (array) $this->errors)));
		$messages = array();
		if (!empty($this->error)) {
			$messages[] = $langs->trans($this->error, ...array_slice($details, 0, 4));
		}
		foreach ($details as $detail) {
			$messages[] = $langs->trans($detail);
		}

		setEventMessages($langs->trans('FieldServiceCloseFailed'), array_values(array_unique($messages)), 'errors');
	}

	/**
	 * Separate operational completion from invoicing.
	 *
	 * Shipment finalization will be added to this same close gate by the
	 * shipment-integration service. For now this persists the billing queue
	 * transition and does not alter Dolibarr core Fichinter status semantics.
	 *
	 * @param CommonObject $object Fichinter being closed
	 * @param User $user Acting user
	 * @return int<-1,1>
	 */
	private function onInterventionClose($object, User $user)
	{
		$shipmentService = new FieldServiceShipmentService($this->db);
		$result = $shipmentService->finalizeWorkOrderShipments($object, $user);
		if ($result < 0) {
			$this->error = $shipmentService->error;
			$this->errors = $shipmentService->errors;
			return -1;
		}

		$state = new FieldServiceWorkOrderState($this->db);
		$result = $state->ensureForIntervention((int) $object->id, $user);
		if ($result < 0) {
			$this->error = $state->error;
			$this->errors = $state->errors;
			return -1;
		}

		$coreBilled = property_exists($object, 'billed') && !empty($object->billed);
		if ($coreBilled) {
			$result = $state->setBillingStatus(FieldServiceWorkOrderState::BILLING_INVOICED, $user);
		} elseif ((int) $state->billing_status === FieldServiceWorkOrderState::BILLING_OPEN) {
			$result = $state->setBillingStatus(FieldServiceWorkOrderState::BILLING_PENDING, $user);
		} else {
			$result = 1;
		}

		if ($result < 0) {
			$this->error = $state->error;
			$this->errors = $state->errors;
			return -1;
		}

		$shipmentService->generateShipmentDocuments($object);

		return 1;
	}

	/**
	 * Synchronize the richer Field Service billing state with the optional
	 * core Fichinter billed flag.
	 *
	 * The legacy trigger names are supported as well, keeping the module
	 * compatible with Dolibarr versions where billed is still a status.
	 *
	 * @param CommonObject $object Fichinter
	 * @param User $user Acting user
	 * @param bool $billed New billed state
	 * @return int<-1,1>
	 */
	private function onBillingClassification($object, User $user, $billed)
	{
		$state = new FieldServiceWorkOrderState($this->db);
		$result = $state->ensureForIntervention((int) $object->id, $user);
		if ($result < 0) {
			$this->error = $state->error;
			$this->errors = $state->errors;
			return -1;
		}

		// Core sends the "unbilled" trigger when a Done work order is reopened too.
		// The status on the object is still the old one at this point. Reopening
		// must not lose that the work was already invoiced.
		$reopened = !$billed
			&& (int) $object->status === Fichinter::STATUS_CLOSED
			&& (int) ($object->context['newstatus'] ?? -1) === Fichinter::STATUS_VALIDATED;
		if ($reopened && (int) $state->billing_status !== FieldServiceWorkOrderState::BILLING_PENDING) {
			return 1;
		}

		if ($billed) {
			$targetStatus = FieldServiceWorkOrderState::BILLING_INVOICED;
		} elseif ($reopened) {
			$targetStatus = FieldServiceWorkOrderState::BILLING_OPEN;
		} else {
			$targetStatus = ((int) $object->status === 3)
				? FieldServiceWorkOrderState::BILLING_PENDING
				: FieldServiceWorkOrderState::BILLING_OPEN;
		}

		$result = $state->setBillingStatus($targetStatus, $user);
		if ($result < 0) {
			$this->error = $state->error;
			$this->errors = $state->errors;
			return -1;
		}

		return 1;
	}
}
