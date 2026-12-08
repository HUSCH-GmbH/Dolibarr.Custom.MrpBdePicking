<?php
/* Copyright (C) 2023   Christian Humpel     <christian.humpel@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

use Luracast\Restler\RestException;
use Luracast\Restler\Util;

require_once DOL_DOCUMENT_ROOT . '/mrp/class/mo.class.php';
require_once DOL_DOCUMENT_ROOT . '/projet/class/project.class.php';
require_once __DIR__.'/mobde.class.php';
require_once __DIR__.'/mopickingline.class.php';
require_once __DIR__.'/mopickingpoint.class.php';
require_once __DIR__.'/moactivitylist.class.php';

// Register before Restler decodes or logs the body, even if the module is disabled.
if (class_exists(Util::class, false)) {
    require_once __DIR__.'/bdepinrequest.class.php';
    BdePinRequest::protectCurrentRequest();
}

/**
 * \file    htdocs/custom/mrpbdepicking/class/api_mrpbdepicking.class.php
 * \ingroup mrpbdepicking
 * \brief   File for API management of MrpBdePicking.
 */

/**
 * API class for MrpBdePicking
 *
 * @access protected
 * @class  DolibarrApiAccess {@requires user,external}
 */
class MrpBdePicking extends DolibarrApi
{

    /**
     * Constructor
     */
    public function __construct()
    {
        global $db, $conf;
        $this->db = $db;
    }

    /**
     * Verify the four-digit BDE PIN of the authenticated internal user. Send {"pin":"0123"} as JSON.
     *
     * @url POST pin/verify
     * @status 204
     * @throws RestException
     */
    public function verifyPin()
    {
        require_once __DIR__.'/bdepin.class.php';
        require_once __DIR__.'/bdepinrequest.class.php';

        $user = DolibarrApiAccess::$user;
        if (!isModEnabled('mrpbdepicking') || !$user || !BdePin::canUse($user)
            || !self::_checkAccessToResource('user', $user->id)) {
            throw new RestException(403);
        }

        $pin = BdePinRequest::takePin();
        try {
            $verified = (new BdePin($this->db))->verify($user, $pin);
        } catch (RuntimeException $exception) {
            throw new RestException(503, 'PIN verification unavailable');
        }
        if (!$verified) {
            throw new RestException(403, 'PIN verification failed');
        }
    }

    /**
     * Assign a picking point or return the existing number.
     *
     * @param int $id Manufacturing order ID
     * @return array{id:int,mrp_pickingpoint:int}
     * @throws RestException
     * @url POST mos/{id}/pickingpoint
     * @status 200
     */
    public function createMoPickingPoint($id)
    {
        global $langs;

        $user = DolibarrApiAccess::$user;
        if (!isModEnabled('mrpbdepicking') || !$user || !MoPickingPoint::canWrite($user)) {
            throw new RestException(403);
        }
        $orderId = (int) $id;
        if ($orderId <= 0) {
            throw new RestException(400);
        }
        if (!self::_checkAccessToResource('mrp', $orderId, 'mrp_mo')) {
            throw new RestException(404, MoPickingPoint::message($langs, 'MrpPickingPointOrderMissing'));
        }

        try {
            $number = (new MoPickingPoint($this->db))->assign($user, $orderId);
        } catch (DomainException $exception) {
            throw new RestException($exception->getCode(), MoPickingPoint::message($langs, $exception->getMessage()));
        } catch (RuntimeException $exception) {
            throw new RestException(500, MoPickingPoint::message($langs, MoPickingPoint::FAILED));
        }

        return array('id' => $orderId, 'mrp_pickingpoint' => $number);
    }

    /**
     * Upload a scanned document to a manufacturing order and optionally request corrections.
     *
     * The file is stored like huschfilemanagement/upload with modulepart=mrp. Each requested correction
     * creates one agenda event assigned to the users selected in the module setup.
     *
     * @param int    $id                            Manufacturing order ID
     * @param string $filename                      Filename without a path
     * @param string $filecontent                   Base64-encoded content
     * @param string $fileencoding                  Content encoding (base64 only)
     * @param bool   $changeDrawingRequested        Request a correction of the drawing
     * @param bool   $changeProductionplanRequested Request a correction of the production plan
     * @return array
     * @throws RestException
     * @url POST mos/{id}/upload
     * @status 201
     */
    public function uploadMoFile($id, $filename, $filecontent, $fileencoding = 'base64', $changeDrawingRequested = false, $changeProductionplanRequested = false)
    {
        global $langs;

        $user = DolibarrApiAccess::$user;
        if (!isModEnabled('mrpbdepicking') || !isModEnabled('huschfilemanagement')
            || !$user || !empty($user->socid) || !$user->hasRight('mrp', 'write')) {
            throw new RestException(403);
        }
        $orderId = (int) $id;
        if ($orderId <= 0) {
            throw new RestException(400);
        }
        require_once __DIR__.'/mocorrectionupload.class.php';
        require_once __DIR__.'/mocorrectionfilestore.class.php';
        $langs->load('mrpbdepicking@mrpbdepicking');
        if (!self::_checkAccessToResource('mrp', $orderId, 'mrp_mo')) {
            throw new RestException(404, $langs->transnoentitiesnoconv(MoCorrectionUpload::ORDER_MISSING));
        }

        try {
            return (new MoCorrectionUpload($this->db, new MoCorrectionFileStore()))->upload(
                $user,
                $orderId,
                $filename,
                $filecontent,
                $fileencoding,
                (bool) $changeDrawingRequested,
                (bool) $changeProductionplanRequested
            );
        } catch (DomainException $exception) {
            throw new RestException($exception->getCode(), $langs->transnoentitiesnoconv($exception->getMessage()));
        } catch (RuntimeException $exception) {
            throw new RestException(500, $langs->transnoentitiesnoconv($exception->getMessage()));
        }
    }

    /**
     * List activities of active manufacturing orders.
     *
     * @param string $workstation_ids  Optional comma-separated workstation IDs (any of the IDs)
     * @param string $view             all (default), next or ready
     * @param string $material         all (default), complete, open or not_required
     * @param int    $limit            Page size, 1 to 500
     * @param int    $page             Zero-based page number
     * @param int    $include_product_details  1 to include readable standard and extra fields of the produced product (requires product read)
     * @return array
     * @throws RestException
     *
     * @url GET moactivities
     */
    public function getMoActivities($workstation_ids = null, $view = 'all', $material = 'all', $limit = 100, $page = 0, $include_product_details = 0)
    {
        $user = DolibarrApiAccess::$user;
        if (!$user->hasRight('mrp', 'read') || $user->socid > 0) {
            throw new RestException(403);
        }
        if (!in_array($include_product_details, array(0, 1, '0', '1'), true)) {
            throw new RestException(400, 'include_product_details must be 0 or 1');
        }
        if ($include_product_details && !$user->hasRight('product', 'read')) {
            throw new RestException(403);
        }

        try {
            $ids = MoActivityList::parseWorkstationIds($workstation_ids);
            $rows = (new MoActivityList($this->db))->fetch($view, $material, $ids, $limit, $page);
            if ($include_product_details && $rows) {
                require_once __DIR__.'/moactivityproduct.class.php';
                $rows = (new MoActivityProduct($this->db, $user))->addDetails($rows);
            }
            return $rows;
        } catch (InvalidArgumentException $exception) {
            throw new RestException(400, $exception->getMessage());
        } catch (RuntimeException $exception) {
            throw new RestException(500, $exception->getMessage());
        }
    }


    /**
     * List active customer orders with stock-based picking and shipping availability.
     *
     * @param int $limit Page size, 1 to 500
     * @param int $page Zero-based page number
     * @param string $sqlfilters Optional availability.status_can_picking and availability.status_can_send filters (0 or 1, joined by AND)
     * @return array
     * @throws RestException
     * @url GET orderavailability
     */
    public function getOrderAvailability($limit = 100, $page = 0, $sqlfilters = '')
    {
        global $langs;

        $user = $this->requireOrderAvailabilityReadAccess();
        require_once __DIR__.'/orderavailability.class.php';

        try {
            return (new OrderAvailability($this->db))->fetch($user, $limit, $page, $sqlfilters);
        } catch (InvalidArgumentException $exception) {
            throw new RestException(400, $exception->getMessage());
        } catch (DomainException $exception) {
            $langs->load('mrpbdepicking@mrpbdepicking');
            throw new RestException(409, $langs->transnoentitiesnoconv($exception->getMessage()));
        } catch (RuntimeException $exception) {
            throw new RestException(500, $exception->getMessage());
        }
    }

    /**
     * List source warehouses with available stock for missing products on an active customer order.
     *
     * @param int $id Customer order ID
     * @return array
     * @throws RestException
     * @url GET orders/{id}/picking-sources
     */
    public function getOrderPickingSources($id)
    {
        global $langs;

        $user = $this->requireOrderAvailabilityReadAccess();
        $orderId = filter_var($id, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        if ($orderId === false) {
            throw new RestException(400, 'Invalid customer order ID');
        }
        if (!self::_checkAccessToResource('commande', $orderId)) {
            throw new RestException(404, 'Order not found');
        }
        require_once __DIR__.'/orderavailability.class.php';

        try {
            $result = (new OrderAvailability($this->db))->pickingSources($user, $orderId);
        } catch (DomainException $exception) {
            $langs->load('mrpbdepicking@mrpbdepicking');
            throw new RestException(409, $langs->transnoentitiesnoconv($exception->getMessage()));
        } catch (RuntimeException $exception) {
            throw new RestException(500, $exception->getMessage());
        }
        if ($result === null) {
            throw new RestException(404, 'Order not found');
        }
        return $result;
    }

    private function requireOrderAvailabilityReadAccess(): User
    {
        $user = DolibarrApiAccess::$user;
        if (!$user || $user->socid > 0 || !$user->hasRight('commande', 'lire') || !$user->hasRight('stock', 'lire')) {
            throw new RestException(403);
        }
        return $user;
    }

    /**
     * List MoBde Objects (For HUSCH extended search)
     *
     * Get a list of MoBde Objects
     *
     * @param string $sortfield Sort field
     * @param string $sortorder Sort order
     * @param int $limit Limit for list
     * @param int $page Page number
     * @param string $sqlfilters Other criteria to filter answers separated by a comma. Syntax example "(t.ref:like:'SO-%') and (t.date_creation:<:'20160101')"
     * @return  array                               Array of order objects
     *
     * @throws RestException
     */
    public function getMoBdeObjects($sortfield = "t.rowid", $sortorder = 'ASC', $limit = 100, $page = 0, $sqlfilters = '')
    {
        global $conf;

        if (!DolibarrApiAccess::$user->rights->mrp->read) {
            throw new RestException(401);
        }

        $obj_ret = array();
        $tmpobject = new MoBde($this->db);
        $tmpProject = new Project($this->db);
        $extrafields = new ExtraFields($this->db);

        // Fetch optionals attributes and labels
        $extrafields->fetch_name_optionals_label($tmpobject->table_element);

        $socid = DolibarrApiAccess::$user->socid ? DolibarrApiAccess::$user->socid : '';

        $restrictonsocid = 0; // Set to 1 if there is a field socid in table of object

        // If the internal user must only see his customers, force searching by him
        $search_sale = 0;
        if ($restrictonsocid && !DolibarrApiAccess::$user->rights->societe->client->voir && !$socid) {
            $search_sale = DolibarrApiAccess::$user->id;
        }

        // Build and execute select
        // --------------------------------------------------------------------
        $sqlForPickableMoLines = $this->CreateMoPickingLinesSqlStatement(new MoPickingLine($this->db), 'orderOverview');
        $sqlForProduceableMos = (new MoActivityList($this->db))->buildOrderReadinessQuery();

        // Definition of array of fields for columns
        $selects = $this->getArrOfSqlSelects($tmpobject);

        $sql = "SELECT t.rowid,";
        $sql .= implode(',', $selects);
        if ($restrictonsocid && (!DolibarrApiAccess::$user->rights->societe->client->voir && !$socid) || $search_sale > 0) {
            $sql .= ", sc.fk_soc, sc.fk_user"; // We need these fields in order to filter by sale (including the case where the user can only see his prospects)
        }
        $sql .= " FROM " . MAIN_DB_PREFIX . $tmpobject->table_element . " AS t LEFT JOIN " . MAIN_DB_PREFIX . $tmpobject->table_element . "_extrafields AS ef ON (ef.fk_object = t.rowid)"; // Modification VMR Global Solutions to include extrafields as search parameters in the API GET call, so we will be able to filter on extrafields
        $sql .= " INNER JOIN " . MAIN_DB_PREFIX . "product as p ON t.fk_product = p.rowid";

        //Integration Project Infos
        $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . $tmpProject->table_element . " AS Y ON t.fk_project = Y.rowid";

        //Integration status_can_picking
        $sql .= " LEFT JOIN (SELECT X.rowid, 1 as status_can_picking FROM (";
        $sql .= " " . $sqlForPickableMoLines;
        $sql .= " ) X GROUP BY X.rowid) xl ON xl.rowid = t.rowid";

        //Integration status_can_produce
        $sql .= " LEFT JOIN (";
        $sql .= " " . $sqlForProduceableMos;
        $sql .= " ) AS readiness ON readiness.fk_mo = t.rowid";

        $sql .= " WHERE 1 = 1";

        // Example of use $mode
        //if ($mode == 1) $sql.= " AND s.client IN (1, 3)";
        //if ($mode == 2) $sql.= " AND s.client IN (2, 3)";

        if ($tmpobject->ismultientitymanaged) {
            $sql .= ' AND t.entity IN (' . getEntity($tmpobject->element) . ')';
        }
        if ($restrictonsocid && (!DolibarrApiAccess::$user->rights->societe->client->voir && !$socid) || $search_sale > 0) {
            $sql .= " AND t.fk_soc = sc.fk_soc";
        }
        if ($restrictonsocid && $socid) {
            $sql .= " AND t.fk_soc = " . ((int)$socid);
        }
        if ($restrictonsocid && $search_sale > 0) {
            $sql .= " AND t.rowid = sc.fk_soc"; // Join for the needed table to filter by sale
        }
        // Insert sale filter
        if ($restrictonsocid && $search_sale > 0) {
            $sql .= " AND sc.fk_user = " . ((int)$search_sale);
        }
        if ($sqlfilters) {
            $errormessage = '';
            $sql .= forgeSQLFromUniversalSearchCriteria($sqlfilters, $errormessage);
            if ($errormessage) {
                throw new RestException(400, 'Error when validating parameter sqlfilters -> ' . $errormessage);
            }
        }

        $sql .= $this->db->order($sortfield, $sortorder);
        if ($limit) {
            if ($page < 0) {
                $page = 0;
            }
            $offset = $limit * $page;

            $sql .= $this->db->plimit($limit + 1, $offset);
        }

        $result = $this->db->query($sql);
        if ($result) {
            $num = $this->db->num_rows($result);
            $i = 0;
            while ($i < $num) {
                $obj = $this->db->fetch_object($result);
                $tmp_object = new MoBde($this->db);
                $tmp_object->setVarsFromFetchObj($obj);
                $tmp_object->fetch_optionals();
                $obj_ret[] = $this->_cleanObjectDatas($tmp_object);

                $i++;
            }
        } else {
            throw new RestException(503, 'Error when retrieve MoBde list');
        }
        return $obj_ret;
    }

    /**
     * List MoPickingLine's
     *
    * List material positions of manufacturing orders. Requires MRP read permission.
     *
     * @param string $sortfield Sort field
     * @param string $sortorder Sort order
     * @param int $limit Limit for list
     * @param int $page Page number
     * @param string $sqlfilters Other criteria to filter answers separated by a comma. Syntax example "(t.ref:like:'SO-%') and (t.date_creation:<:'20160101')"
        * @param string $mode active (default): all active material positions; actionable: active positions with remaining quantity and stock in the picking warehouse; all: active positions plus fully picked positions of completed orders
        * @return  array                               Array of material positions
     *
     * @throws RestException
     */
    public function getMoPickingLines($sortfield = "t.rowid", $sortorder = 'ASC', $limit = 100, $page = 0, $sqlfilters = '', $mode = 'active')
    {
        if (!DolibarrApiAccess::$user->rights->mrp->read) {
            throw new RestException(401);
        }
        if (!in_array($mode, array('active', 'actionable', 'all'), true)) {
            throw new RestException(400, 'Invalid mode: expected active, actionable or all');
        }

        $obj_ret = array();
        $tmpobject = new MoPickingLine($this->db);

        $socid = DolibarrApiAccess::$user->socid ? DolibarrApiAccess::$user->socid : '';

        $restrictonsocid = 0; // Set to 1 if there is a field socid in table of object

        // If the internal user must only see his customers, force searching by him
        $search_sale = 0;
        if ($restrictonsocid && !DolibarrApiAccess::$user->rights->societe->client->voir && !$socid) {
            $search_sale = DolibarrApiAccess::$user->id;
        }

        // Build and execute select
        // --------------------------------------------------------------------

        $sql = "SELECT * FROM (";
        $sql .= " " . $this->CreateMoPickingLinesSqlStatement($tmpobject, $mode);
        $sql .= " ) AS t";
        $sql .= " WHERE 1 = 1";
        if ($mode === 'actionable') {
            $sql .= " AND t.qtytoconsum > 0";
        } elseif ($mode === 'all') {
            $sql .= " AND (t.status <> " . Mo::STATUS_PRODUCED . " OR t.qtytoconsum = 0)";
        }

        if ($tmpobject->ismultientitymanaged) {
            $sql .= " AND t.entity IN (" . getEntity($tmpobject->element) . ")";
        }
        if ($restrictonsocid && (!DolibarrApiAccess::$user->rights->societe->client->voir && !$socid) || $search_sale > 0) {
            $sql .= " AND t.fk_soc = sc.fk_soc";
        }
        if ($restrictonsocid && $socid) {
            $sql .= " AND t.fk_soc = " . ((int)$socid);
        }
        if ($restrictonsocid && $search_sale > 0) {
            $sql .= " AND t.rowid = sc.fk_soc"; // Join for the needed table to filter by sale
        }
        // Insert sale filter
        if ($restrictonsocid && $search_sale > 0) {
            $sql .= " AND sc.fk_user = " . ((int)$search_sale);
        }

        if ($sqlfilters) {
            $errormessage = '';
            $sql .= forgeSQLFromUniversalSearchCriteria($sqlfilters, $errormessage);
            if ($errormessage) {
                throw new RestException(400, 'Error when validating parameter sqlfilters -> '.$errormessage);
            }
        }

        $order = $this->db->order($sortfield, $sortorder);
        $sql .= $order ? $order . ', t.molinerowid ASC' : ' ORDER BY t.molinerowid ASC';
        if ($limit) {
            if ($page < 0) {
                $page = 0;
            }
            $offset = $limit * $page;

            $sql .= $this->db->plimit($limit, $offset);
        }

        $result = $this->db->query($sql);
        if ($result) {
            $num = $this->db->num_rows($result);
            $i = 0;
            while ($i < $num) {
                $obj = $this->db->fetch_object($result);
                $tmp_object = new MoPickingLine($this->db);
                $tmp_object->setVarsFromFetchObj($obj);
                $tmp_object->fetch_optionals();
                $obj_ret[] = $this->_cleanObjectDatas($tmp_object);

                $i++;
            }
        } else {
            throw new RestException(503, 'Error when retrieve MO list');
        }
        if (!count($obj_ret)) {
            throw new RestException(404, 'No MO found');
        }
        return $obj_ret;
    }

    // phpcs:disable PEAR.NamingConventions.ValidFunctionName.PublicUnderscore

    /**
     * Clean sensible object datas
     *
     * @param Object $object Object to clean
     * @return  Object              Object with cleaned properties
     */
    protected function _cleanObjectDatas($object)
    {
        // phpcs:enable
        $object = parent::_cleanObjectDatas($object);

        unset($object->rowid);
        unset($object->canvas);

        unset($object->name);
        unset($object->lastname);
        unset($object->firstname);
        unset($object->civility_id);
        unset($object->statut);
        unset($object->state);
        unset($object->state_id);
        unset($object->state_code);
        unset($object->region);
        unset($object->region_code);
        unset($object->country);
        unset($object->country_id);
        unset($object->country_code);
        unset($object->barcode_type);
        unset($object->barcode_type_code);
        unset($object->barcode_type_label);
        unset($object->barcode_type_coder);
        unset($object->total_ht);
        unset($object->total_tva);
        unset($object->total_localtax1);
        unset($object->total_localtax2);
        unset($object->total_ttc);
        unset($object->fk_account);
        unset($object->comments);
        unset($object->note);
        unset($object->mode_reglement_id);
        unset($object->cond_reglement_id);
        unset($object->cond_reglement);
        unset($object->shipping_method_id);
        unset($object->fk_incoterms);
        unset($object->label_incoterms);
        unset($object->location_incoterms);

        // If object has lines, remove $this->db property
        if (isset($object->lines) && is_array($object->lines) && count($object->lines) > 0) {
            $nboflines = count($object->lines);
            for ($i = 0; $i < $nboflines; $i++) {
                $this->_cleanObjectDatas($object->lines[$i]);

                unset($object->lines[$i]->lines);
                unset($object->lines[$i]->note);
            }
        }

        return $object;
    }

    private function CreateMoPickingLinesSqlStatement(MoPickingLine $tmpobject, $mode)
    {
        $orderOverview = $mode === 'orderOverview';
        $stockJoin = 's.fk_product = p.rowid';
        if (!$orderOverview) {
            $warehouse = 'CASE WHEN l.fk_warehouse > 0 THEN l.fk_warehouse';
            if (getDolGlobalString('STOCK_CONSUMPTION_FROM_MANUFACTURING_WAREHOUSE')) {
                $warehouse .= ' WHEN t.fk_warehouse > 0 THEN t.fk_warehouse';
            }
            $warehouse .= ' WHEN p.fk_default_warehouse > 0 THEN p.fk_default_warehouse END';
            $stockJoin .= ' AND s.fk_entrepot = (' . $warehouse . ')';
            $tmpobject->fields['warehousetoconsume']['sqlSelect'] = '(' . $warehouse . ') AS warehousetoconsume';
            $stockDecimals = getDolGlobalInt('MAIN_MAX_DECIMALS_STOCK', 5);
            $tmpobject->fields['qtytoconsum']['sqlSelect'] = 'ROUND(' . MoPickingLine::SQL_QTY_TO_CONSUME . ', ' . $stockDecimals . ') AS qtytoconsum';
        }

        $sql = 'SELECT t.rowid,t.entity,';
        $sql .= implode(',', $this->getArrOfSqlSelects($tmpobject));
        $sql .= " FROM " . MAIN_DB_PREFIX . "mrp_production as l";
        $sql .= " INNER JOIN " . MAIN_DB_PREFIX . "product as p ON p.rowid = l.fk_product";
        $sql .= " INNER JOIN " . MAIN_DB_PREFIX . $tmpobject->table_element . " as t ON l.fk_mo = t.rowid";
        $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product_stock as s ON " . $stockJoin;
        $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product AS tp ON t.fk_product = tp.rowid"; // Target Product Join

        $sqlConsumed = "SELECT fk_mrp_production, SUM(qty) AS qty_consumed";
        $sqlConsumed .= " FROM " . MAIN_DB_PREFIX . "mrp_production";
        $sqlConsumed .= " WHERE role = 'consumed'";
        $sqlConsumed .= " GROUP BY fk_mrp_production";

        $sql .= " LEFT JOIN (" . $sqlConsumed . ") as tChild ON l.rowid = tChild.fk_mrp_production";
        $statuses = array(Mo::STATUS_VALIDATED, Mo::STATUS_INPROGRESS);
        if ($mode === 'all') {
            $statuses[] = Mo::STATUS_PRODUCED;
        }
        $sql .= " WHERE l.role = 'toconsume' AND t.status IN (" . implode(',', $statuses) . ")";
        if ($mode === 'actionable' || $orderOverview) {
            $sql .= " AND s.reel > 0";
        }
        if ($orderOverview) {
            $sql .= ' AND p.fk_product_type = ' . Product::TYPE_PRODUCT . ' AND l.disable_stock_change = 0';
            $sql .= ' AND ROUND(' . MoPickingLine::SQL_QTY_TO_CONSUME . ', ' . getDolGlobalInt('MAIN_MAX_DECIMALS_STOCK', 5) . ') > 0';
        }

        return $sql;
    }

    /**
     * @param CommonObject $tmpobject
     * @return array
     */
    private function getArrOfSqlSelects(CommonObject $tmpobject): array
    {
        $arrayfields = array();
        foreach ($tmpobject->fields as $key => $val) {
            // If $val['visible']==0, then we never show the field
            if (!empty($val['visible'])) {
                $visible = (int)dol_eval($val['visible'], 1, 1, '1');
                $arrayfields[$key] = array(
                    'label' => $val['label'],
                    'checked' => (($visible < 0) ? 0 : 1),
                    'enabled' => ($visible != 3 && $visible != -2 && dol_eval($val['enabled'], 1, 1, '1')),
                    'position' => $val['position'],
                    'help' => isset($val['help']) ? $val['help'] : ''
                );
                if (!empty($val['sqlSelect'])) {
                    $arrayfields[$key]['sqlSelect'] = $val['sqlSelect'];
                }
            }
        }

        $keys = array_keys($arrayfields);
        $selects = array();
        foreach ($keys as $key) {
            $select = '';
            if (!empty($arrayfields[$key]['sqlSelect'])) {
                $select = $arrayfields[$key]['sqlSelect'];
            } else {
                $select = 't.' . $key;
            }

            $selects[] = $select;
        }
        return $selects;
    }

}
