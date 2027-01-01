<?php

namespace app\service\admin\finance;

use app\model\finance\UserRechargeOrder;
use app\model\finance\UserWithdrawApply;
use app\model\promotion\RechargeSetting;
use app\model\user\User;
use app\service\admin\user\UserService;
use app\service\common\BaseService;
use exceptions\ApiException;
use think\facade\Db;
use utils\Time;
use utils\Util;

/**
 * 充值申请服务类
 */
class UserRechargeOrderService extends BaseService
{
    public function __construct()
    {
    }

    /**
     * 获取筛选结果
     *
     * @param array $filter
     * @return array
     */
    public function getFilterResult(array $filter): array
    {
        $query = $this->filterQuery($filter)->with(["user"])->append(["status_type"]);
        $result = $query->page($filter['page'], $filter['size'])->select();
        return $result->toArray();
    }

    /**
     * 获取筛选结果数量
     *
     * @param array $filter
     * @return int
     */
    public function getFilterCount(array $filter): int
    {
        $query = $this->filterQuery($filter);
        $count = $query->count();
        return $count;
    }

    /**
     * 筛选查询
     *
     * @param array $filter
     * @return object
     */
    public function filterQuery(array $filter): object
    {
        $query = UserRechargeOrder::query();
        // 处理筛选条件

        if (isset($filter['keyword']) && !empty($filter['keyword'])) {
            $query->username($filter["keyword"]);
        }

        if (isset($filter['sort_field'], $filter['sort_order']) && !empty($filter['sort_field']) && !empty($filter['sort_order'])) {
            $query->order($filter['sort_field'], $filter['sort_order']);
        }

        if (isset($filter["status"]) && $filter["status"] != -1) {
            $query->where('status', $filter["status"]);
        }

        // 支付时间
        if (isset($filter['pay_time']) && !empty($filter['pay_time'])) {
            $filter['pay_time'] = is_array($filter['pay_time']) ? $filter['pay_time'] : explode(',', $filter['pay_time']);
            list($start_date, $end_date) = $filter['pay_time'];
            $start_date = Time::toTime($start_date);
            $end_date = Time::toTime($end_date) + 86400;
            $query->whereTime('paid_time', 'between', [$start_date, $end_date]);
        }

        if (isset($filter["user_id"]) && $filter["user_id"] > 0) {
            $query->where('user_id', $filter["user_id"]);
        }
        return $query;
    }

    /**
     * 获取详情
     *
     * @param int $id
     * @return UserRechargeOrder
     * @throws ApiException
     */
    public function getDetail(int $id): UserRechargeOrder
    {
        $result = UserRechargeOrder::query()->with(["user"])->
         where('order_id', $id)->append(["status_type"])->find();

        if (!$result) {
            throw new ApiException(/** LANG */ Util::lang('充值申请不存在'));
        }

        return $result;
    }

    /**
     * 获取名称
     *
     * @param int $id
     * @return string|null
     */
    public function getName(int $id): ?string
    {
        return UserRechargeOrder::where('order_id', $id)->value('postscript');
    }

    /**
     * 添加充值申请
     * @param array $data
     * @return int
     */
    public function createUserRechargeOrder(array $data): int
    {
        $result = UserRechargeOrder::create($data);
        return $result->getKey();
    }

    /**
     * 执行充值申请更新
     * @param int $id
     * @param array $data
     * @return bool
     * @throws ApiException
     */
    public function updateUserRechargeOrder(int $id, array $data): bool
    {
        $update_data = ['status' => $data['status'],'postscript' => $data['postscript']];
        if ($data["status"] == 1) {
            $update_data["paid_time"] = Time::now();
        }
        if (!$id) {
            throw new ApiException(/** LANG */ '#id错误');
        }
        $order = $this->getDetail($id);
        if ($order->status == 1) {
            throw new ApiException(/** LANG */ '该笔充值申请已支付，不能修改');
        }

        $result = UserRechargeOrder::where('order_id', $id)->save($update_data);
        if ($result !== false) {
            // 处理状态已完成
            if ($update_data['status'] == 1) {
                //更新用户余额
                app(UserService::class)->incBalance($order['amount'] + $order['discount_money'], $order['user_id'],$data['postscript']);
            }
            return true;
        }
        return false;
    }

    /**
     * 删除充值申请
     *
     * @param int $id
     * @return bool
     */
    public function deleteUserRechargeOrder(int $id): bool
    {
        if (!$id) {
            throw new ApiException(/** LANG */ '#id错误');
        }
        $result = UserRechargeOrder::destroy($id);
        return $result !== false;
    }

    /**
     * 充值用户数量
     * @param array $data
     * @return mixed
     */
    public function getRechargeUserTotal(array $data)
    {
        return $this->filterQuery([
            'pay_time' => $data,
            'status' => UserRechargeOrder::STATUS_SUCCESS
        ])->group("user_id")->count();
    }

    /**
     * 充值申请
     * @param int $id
     * @param float $amount
     * @param int $user_id
     * @return int
     * @throws ApiException
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function rechargeOperation(int $id, float $amount, int $user_id): int
    {
        if (!empty($amount)) {
            $discount_money = RechargeSetting::where('money', '<=', $amount)->order('money', 'DESC')->value('discount_money');
            $discount_money = empty($discount_money) ? 0 : floatval($discount_money);
        } else {
            $recharge = RechargeSetting::field("money,discount_money")->where("is_show", 1)->find($id);
            if (empty($recharge)) {
                throw new ApiException(/** LANG */ Util::lang("充值金额错误"));
            }
            $amount = $recharge->money;
            $discount_money = $recharge->discount_money;
        }
        $user_recharge_order = [
            "user_id" => $user_id,
            "amount" => $amount,
            "discount_money" => $discount_money,
        ];
        $result = UserRechargeOrder::create($user_recharge_order);

        return $result->order_id;
    }

    /**
     * 申请记录列表
     * @param array $filter
     * @param int $user_id
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function getAccountDetails(array $filter, int $user_id): array
    {
        // 提现信息
        $withdraw_query = UserWithdrawApply::field("amount,add_time,postscript,status")->where("user_id", $user_id);
        // 充值信息
        $recharge_query = UserRechargeOrder::field("amount,add_time,postscript,status")->where("user_id", $user_id);

        if (isset($filter["status"]) && $filter["status"] != -1) {
            $withdraw_query->where("status", $filter["status"]);
            $recharge_query->where("status", $filter["status"]);
        }

        $withdraw_apply = $withdraw_query->append(["status_type"])->select();
        foreach ($withdraw_apply as $value) {
            $value->type = Util::lang("提现");
        }
        $recharge_order = $recharge_query->append(["status_type"])->select();
        foreach ($recharge_order as $value) {
            $value->type = Util::lang("充值");
        }
        $data = array_merge($withdraw_apply->toArray(), $recharge_order->toArray());

        // 二维数组排序
        array_multisort(array_column($data, $filter["sort_field"] ?? "add_time"), SORT_DESC, $data);
        $count = count($data);
        // 分页
        $data = array_slice($data, (($filter["page"] ?? 1) - 1) * ($filter["size"] ?? 15), ($filter["size"] ?? 15));
        return [
            "count" => $count,
            "list" => $data,
        ];
    }

    /**
     * 充值金额列表
     * @param array $filter
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function getSettingList(array $filter): array
    {
        $query = RechargeSetting::where("is_show", 1);
        if (isset($filter["sort_field"], $filter["sort_order"]) && !empty($filter["sort_field"]) && !empty($filter["sort_order"])) {
            $query->order($filter["sort_field"], $filter["sort_order"]);
        }
        $count = $query->count();
        $result = $query->select();
        return [
            "count" => $count,
            "list" => $result,
        ];
    }

    /**
     * 设置充值订单已支付
     * @param int $order_id
     * @return void
     * @throws ApiException
     */
    public function setRechargePaid(int $order_id): void
    {
        Db::transaction(function () use ($order_id): void {
            $order = UserRechargeOrder::where('order_id', $order_id)->lock(true)->find();
            if (!$order) {
                throw new ApiException(/** LANG */ Util::lang('充值申请不存在'));
            }
            if ((int)$order->status === UserRechargeOrder::STATUS_SUCCESS) {
                return;
            }
            if ((int)$order->status !== UserRechargeOrder::STATUS_WAIT) {
                throw new ApiException(/** LANG */ Util::lang('充值订单状态错误'));
            }

            $update_data = [
                'status' => UserRechargeOrder::STATUS_SUCCESS,
                'paid_time' => Time::now(),
            ];
            $updated = UserRechargeOrder::where('order_id', $order_id)
                ->where('status', UserRechargeOrder::STATUS_WAIT)
                ->save($update_data);
            if ($updated === false || $updated === 0) {
                throw new ApiException(Util::lang('充值订单状态更新失败'));
            }

            $user = User::where('user_id', $order->user_id)->lock(true)->find();
            if (!$user) {
                throw new ApiException(Util::lang('会员不存在'));
            }

            app(UserService::class)->incBalance(
                (float)$order->amount + (float)$order->discount_money,
                (int)$order->user_id,
                (string)$order->postscript
            );
        });
    }

}
