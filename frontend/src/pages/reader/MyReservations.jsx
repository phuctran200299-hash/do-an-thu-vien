import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { cancelReservationApi, getMyReservationsApi } from "../../api/reservations";
import { useDialog } from "../../context/DialogContext";
import { fmtDate, fmtDateTime } from "../../components/admin/format";

const STATUS_LABEL = {
  cho_sach: { label: "Đang chờ", className: "bg-yellow-100 text-yellow-800" },
  hoan_tat: { label: "Hoàn tất", className: "bg-gray-100 text-gray-600" },
  da_huy: { label: "Đã huỷ", className: "bg-gray-100 text-gray-500" },
  het_han: { label: "Hết hạn", className: "bg-gray-100 text-gray-500" },
};

export default function MyReservations() {
  const { notify, confirm } = useDialog();
  const [reservations, setReservations] = useState(null);

  const load = () => {
    getMyReservationsApi().then((res) => setReservations(res.data.reservations));
  };

  useEffect(load, []);

  const handleCancel = async (id) => {
    if (!(await confirm("Huỷ lượt đặt trước này? Bạn sẽ mất vị trí trong hàng chờ.", { title: "Huỷ đặt trước", confirmLabel: "Huỷ đặt trước", danger: true }))) return;
    try {
      await cancelReservationApi(id);
      load();
    } catch (e) {
      notify(e.response?.data?.message || "Không thể huỷ lượt đặt trước này.", "error");
      load();
    }
  };

  return (
    <div>
      <h1 className="mb-4 text-xl font-bold text-gray-900">Sách đã đặt trước</h1>
      <p className="mb-4 text-sm text-gray-500">
        Bạn được xếp hàng theo thứ tự đặt trước. Khi đến lượt, sách được giữ cho bạn 3 ngày: hãy vào trang chi tiết sách để đăng ký mượn, quá hạn lượt đặt sẽ tự huỷ.
      </p>

      {!reservations && <p className="text-gray-500">Đang tải...</p>}
      {reservations && reservations.length === 0 && <p className="text-gray-500">Bạn chưa đặt trước cuốn sách nào.</p>}

      <div className="space-y-3">
        {reservations?.map((r) => {
          const info = STATUS_LABEL[r.status] || { label: r.status, className: "bg-gray-100 text-gray-700" };
          return (
            <div key={r.id} className="card flex items-center justify-between p-4">
              <div>
                <Link to={`/sach/${r.book?.id}`} className="font-medium text-primary-700 hover:underline">
                  {r.book?.title}
                </Link>
                <p className="text-xs text-gray-500">Đặt trước lúc: {fmtDate(r.created_at)}</p>
                {r.status === "cho_sach" && (
                  <p className={`text-xs ${r.can_borrow ? "font-medium text-green-700" : "text-gray-500"}`}>
                    {r.can_borrow ? `Đã đến lượt bạn - đăng ký mượn trước ${fmtDateTime(r.expires_at)}` : `Vị trí trong hàng chờ: #${r.position}`}
                  </p>
                )}
              </div>
              <div className="flex items-center gap-3">
                <span className={`badge ${info.className}`}>{info.label}</span>
                {r.status === "cho_sach" && (
                  <button onClick={() => handleCancel(r.id)} className="text-sm text-red-600 hover:underline">
                    Huỷ
                  </button>
                )}
              </div>
            </div>
          );
        })}
      </div>
    </div>
  );
}
