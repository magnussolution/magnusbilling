<?php

/**
 * Shared read-only behavior for CDR summaries grouped by prefix.
 */
abstract class CallSummaryPrefixController extends Controller
{
    public $extraValues = ['idPrefix' => 'prefix,destination'];
    public $join = 'JOIN pkg_prefix c ON t.id_prefix = c.id';
    public $fieldsFkReport = [
        'id_prefix' => [
            'table' => 'pkg_prefix',
            'pk' => 'id',
            'fieldReport' => 'prefix',
        ],
        'id' => [
            'table' => 'pkg_prefix',
            'pk' => 'id',
            'fieldReport' => 'destination',
        ],
    ];

    public function actionRead($asJson = true, $condition = null)
    {
        if (!Yii::app()->session['isAdmin']) {
            echo json_encode([
                $this->nameRoot => [],
                $this->nameCount => 0,
                $this->nameSum => [],
            ]);
            return;
        }
        parent::actionRead($asJson, $condition);
    }

    public function recordsExtraSum($records = [])
    {
        if (!$records) {
            return $records;
        }
        foreach ($records as $value) {
            $records[0]->sumsessiontime += $value['sessiontime'] / 60;
            $records[0]->sumsessionbill += $value['sessionbill'];
            $records[0]->sumbuycost += $value['buycost'];
            $records[0]->sumnbcall += $value['nbcall'];
            $records[0]->sumnbcallfail += $value['nbcall_fail'];
        }
        $this->nameSum = 'sum';
        return $records;
    }

    public function replaceOrder()
    {
        parent::replaceOrder();
        $this->order = preg_replace(
            '/^markup\s+(ASC|DESC)$/i',
            '((t.sessionbill - t.buycost) / NULLIF(t.buycost, 0)) $1',
            $this->order
        );
        return $this->order;
    }

    public function columnsReplace($arrayColumns)
    {
        foreach ($arrayColumns as $key => $column) {
            if ($column === 'markup') {
                $arrayColumns[$key] =
                    'IF(t.buycost = 0, 0, (t.sessionbill - t.buycost) / t.buycost * 100) AS markup';
            }
        }
        return parent::columnsReplace($arrayColumns);
    }

    public function getAttributesModels($models, $itemsExtras = [])
    {
        $attributes = [];
        foreach ($models as $key => $item) {
            $attributes[$key] = $item->attributes;
            $profit = (float) $item->sessionbill - (float) $item->buycost;
            $attributes[$key]['lucro'] = $profit;
            $attributes[$key]['markup'] = (float) $item->buycost == 0.0
                ? 0
                : $profit / (float) $item->buycost * 100;
            $attributes[$key]['sessiontime'] = (float) $item->sessiontime / 60;

            if (isset($item->month)) {
                $attributes[$key]['month'] = substr($item->month, 0, 4) . '-' . substr($item->month, 4);
            }

            $sumProfit = (float) $item->sumsessionbill - (float) $item->sumbuycost;
            $attributes[$key]['sumsessiontime'] = $item->sumsessiontime;
            $attributes[$key]['sumsessionbill'] = $item->sumsessionbill;
            $attributes[$key]['sumbuycost'] = $item->sumbuycost;
            $attributes[$key]['sumlucro'] = $sumProfit;
            $attributes[$key]['summarkup'] = (float) $item->sumbuycost == 0.0
                ? 0
                : $sumProfit / (float) $item->sumbuycost * 100;
            $attributes[$key]['sumnbcall'] = $item->sumnbcall;
            $attributes[$key]['sumnbcallfail'] = $item->sumnbcallfail;

            foreach ($itemsExtras as $relation => $fields) {
                if (!isset($item->$relation)) {
                    continue;
                }
                foreach (explode(',', $fields) as $field) {
                    if (isset($item->$relation->$field)) {
                        $attributes[$key][$relation . $field] = $item->$relation->$field;
                    }
                }
            }
        }
        return $attributes;
    }
}
