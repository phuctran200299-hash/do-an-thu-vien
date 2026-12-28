import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { cancelBorrowApi, getMyBorrowsApi } from "../../api/borrows";
import { payBorrowApi, renewBorrowApi } from "../../api/payments";
import StatusBadge from "../../components/StatusBadge";
import { useDialog } from "../../context/DialogContext";
import { Pagination } from "../../components/admin/ui";
import { fmtDate } from "../../components/admin/format";

const TABS = [
  { value: "", label: "Tất cả" },
  { value: "cho_xac_nhan", label: "Chờ xác nhận" },
  { value: "dang_muon", label: "Đang mượn" },
  { value: "qua_han", label: "Quá hạn" },
  { value: "da_tra", label: "Đã trả" },
  { value: "da_huy", label: "Đã huỷ" },
];

export default function MyBorrows() {
  const { notify, confirm } = useDialog();
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState("");
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);

  const load = () => {
    setLoading(true);
    getMyBorrowsApi({ status, page })
      .then((res) => setData(res.data))
      .finally(() => setLoading(false));
  };

  useEffect(load, [status, page]);

  const handleCancel = async (id) => {
    if (!(await confirm("Huỷ yêu cầu mượn này?", { title: "Huỷ yêu cầu", confirmLabel: "Huỷ yêu cầu", danger: true }))) return;
    try {
      await cancelBorrowApi(id);
      load();
    } catch (e) {
      notify(e.response?.data?.message || "Không thể huỷ yêu cầu này.", "error");
      load();
    }
  };

  const handlePay = async (id) => {
    try {
      const res = await payBorrowApi(id);
      notify(res.data.message, "success");
      load();
    } catch (e) {
      notify(e.response?.data?.message || "Thanh toán thất bại.", "error");
    }
  };

  const handleRenew = async (id) => {
    try {
      const res = await renewBorrowApi(id);
      notify(res.data.message, "success");
      load();
    } catch (e) {
      notify(e.response?.data?.message || "Không thể gia hạn.", "error");
    }
  };

  return (
    <div>
      <h1 className="mb-4 text-xl font-bold text-gray-900">Sách của tôi</h1>

      <div className="mb-4 flex flex-wrap gap-2">
        {TABS.map((t) => (
          <button
            key={t.value}
            onClick={() => {
              setStatus(t.value);
              setPage(1);
            }}
            className={`rounded-full px-3 py-1.5 text-sm ${
              status === t.value ? "bg-primary-600 text-white" : "bg-white border text-gray-600 hover:bg-gray-50"
            }`}
          >
            {t.label}
          </button>
        ))}
      </div>

      {loading && <p className="text-gray-500">Đang tải...</p>}

      {data && (
        <div className="overflow-x-auto card">
          <table className="min-w-full divide-y divide-gray-200 text-sm">
            <thead className="bg-gray-50">
              <tr>
                <th className="px-4 py-3 text-left font-medium text-gray-500">Sách</th>
                <th className="px-4 py-3 text-left font-medium text-gray-500">Ngày mượn</th>
                <th className="px-4 py-3 text-left font-medium text-gray-500">Hạn trả</th>
                <th className="px-4 py-3 text-left font-medium text-gray-500">Ngày trả</th>
                <th className="px-4 py-3 text-left font-medium text-gray-500">Trạng thái</th>
                <th className="px-4 py-3 text-left font-medium text-gray-500">Thanh toán / Phạt</th>
                <th className="px-4 py-3"></th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-100">
              {data.data.map((r) => {
                const unpaidPayment = r.payments?.find((p) => p.payment_status === "pending");
                const unpaidFine = r.fines?.find((f) => f.status === "unpaid");
                return (
                  <tr key={r.id}>
                    <td className="px-4 py-3">
                      <Link to={`/sach/${r.book?.id}`} className="font-medium text-primary-700 hover:underline">
                        {r.book?.title}
                      </Link>
                      {r.renewed_count > 0 && <p className="text-xs text-gray-400">Đã gia hạn {r.renewed_count} lần</p>}
                    </td>
                    <td className="whitespace-nowrap px-4 py-3">{fmtDate(r.borrow_date)}</td>
                    <td className="whitespace-nowrap px-4 py-3">{fmtDate(r.due_date)}</td>
                    <td className="whitespace-nowrap px-4 py-3">{fmtDate(r.return_date)}</td>
                    <td className="px-4 py-3">
                      <StatusBadge status={r.status} />
                    </td>
                    <td className="px-4 py-3">
                      {unpaidPayment && (
                        <span className="badge bg-yellow-100 text-yellow-800">
                          Chờ thanh toán {Number(unpaidPayment.amount).toLocaleString("vi-VN")}đ
                        </span>
                      )}
                      {unpaidFine && (
                        <span className="badge bg-red-100 text-red-700">
                          Phạt {Number(unpaidFine.amount).toLocaleString("vi-VN")}đ
                        </span>
                      )}
                      {!unpaidPayment && !unpaidFine && "-"}
                    </td>
                    <td className="px-4 py-3 text-right space-x-2 whitespace-nowrap">
                      {r.status === "cho_xac_nhan" && (
                        <button onClick={() => handleCancel(r.id)} className="text-sm text-red-600 hover:underline">
                          Huỷ
                        </button>
                      )}
                      {unpaidPayment && (
                        <button onClick={() => handlePay(r.id)} className="text-sm text-primary-600 hover:underline">
                          Thanh toán
                        </button>
                      )}
                      {r.status === "dang_muon" && r.renewed_count === 0 && (
                        <button onClick={() => handleRenew(r.id)} className="text-sm text-green-600 hover:underline">
                          Gia hạn
                        </button>
                      )}
                    </td>
                  </tr>
                );
              })}
              {data.data.length === 0 && (
                <tr>
                  <td colSpan={7} className="px-4 py-8 text-center text-gray-500">
                    Không có dữ liệu.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
          <Pagination meta={data} onChange={setPage} />
        </div>
      )}
    </div>
  );
}
