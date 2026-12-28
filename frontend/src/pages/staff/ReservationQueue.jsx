import { useCallback, useEffect, useState } from "react";
import { Hourglass } from "lucide-react";
import { getReservationsApi, lendReservationApi, removeReservationApi } from "../../api/reservations";
import { useDialog } from "../../context/DialogContext";
import { Alert, BookCell, DataTable, PageHeader, Pagination, Tabs, UserCell } from "../../components/admin/ui";
import { fmtDateTime, money } from "../../components/admin/format";

const TABS = [
  { value: "cho_sach", label: "Đang chờ", tone: "bg-amber-100 text-amber-700" },
  { value: "hoan_tat", label: "Hoàn tất" },
  { value: "het_han", label: "Hết hạn" },
  { value: "da_huy", label: "Đã huỷ" },
];

export default function ReservationQueue() {
  const [status, setStatus] = useState("cho_sach");
  const [page, setPage] = useState(1);
  const [data, setData] = useState(null);
  const [counts, setCounts] = useState({});

  const { confirm } = useDialog();
  const [alert, setAlert] = useState(null);
  const [busyId, setBusyId] = useState(null);

  const load = useCallback(() => {
    setData(null);
    getReservationsApi({ status, page })
      .then((res) => {
        setData(res.data);
        setCounts(res.data.counts);
      })
      .catch((e) => {
        setData({ data: [] });
        setAlert({ tone: "error", message: e.response?.status === 429 ? "Bạn thao tác quá nhanh, vui lòng đợi một phút rồi tải lại." : "Không tải được hàng chờ." });
      });
  }, [status, page]);

  useEffect(load, [load]);

  const runAction = async (action, id, message, options) => {
    if (!(await confirm(message, options))) return;
    setBusyId(id);
    try {
      const res = await action(id);
      setAlert({ tone: "success", message: res.data.message });
    } catch (e) {
      setAlert({ tone: "error", message: e.response?.data?.message || "Có lỗi xảy ra." });
    } finally {
      setBusyId(null);
      load();
    }
  };

  const lend = (r) => {
    const fee = Number(r.book?.borrow_fee) > 0 ? ` Nhớ thu phí mượn ${money(r.book.borrow_fee)} tại quầy.` : "";
    const jump = r.position > 1 ? ` Người này đang đứng thứ ${r.position}, bạn đang cho mượn trước những người phía trên.` : "";
    runAction(lendReservationApi, r.id, `Lập phiếu cho ${r.user?.name} mượn "${r.book?.title}"?${jump}${fee}`, { confirmLabel: "Cho mượn" });
  };

  const remove = (r) =>
    runAction(removeReservationApi, r.id, `Huỷ lượt đặt trước của ${r.user?.name}? Người phía sau sẽ được dồn lên.`, {
      confirmLabel: "Huỷ lượt",
      danger: true,
    });

  return (
    <div>
      <PageHeader
        icon={Hourglass}
        title="Hàng chờ đặt trước"
        subtitle="Đến lượt, độc giả được giữ sách 3 ngày; quá hạn lượt tự huỷ và chuyển cho người tiếp theo."
      />

      <Tabs
        tabs={TABS.map((t) => ({ ...t, count: counts && (counts[t.value] ?? 0) }))}
        value={status}
        onChange={(v) => {
          setStatus(v);
          setPage(1);
        }}
      />

      <Alert message={alert?.message} tone={alert?.tone} onClose={() => setAlert(null)} />

      <DataTable
        loading={!data}
        colSpan={5}
        empty="Không có lượt đặt trước nào."
        head={
          <>
            <th>#</th>
            <th>Độc giả</th>
            <th>Sách</th>
            <th>Đặt lúc / Hạn mượn</th>
            <th className="!text-right">Thao tác</th>
          </>
        }
        footer={<Pagination meta={data} onChange={setPage} />}
      >
        {(data?.data || []).map((r, i) => (
          <tr key={r.id}>
            <td className="w-12 font-bold text-gray-400">{(data.from || 1) + i}</td>
            <td>
              <UserCell user={r.user} />
            </td>
            <td className="min-w-[200px]">
              <BookCell book={r.book} sub={`Còn ${r.book?.available_quantity ?? 0} / ${r.book?.quantity ?? 0} bản`} />
            </td>
            <td className="whitespace-nowrap">
              {fmtDateTime(r.created_at)}
              {r.status === "cho_sach" && (
                <p className={`text-xs ${r.expires_at ? "font-medium text-amber-700" : "text-gray-500"}`}>
                  {r.expires_at ? `Hạn: ${fmtDateTime(r.expires_at)}` : `Chưa đến lượt (#${r.position})`}
                </p>
              )}
            </td>
            <td className="whitespace-nowrap text-right">
              {r.status === "cho_sach" && (
                <div className="flex justify-end gap-2">
                  <button type="button" className="btn-primary" disabled={busyId === r.id || !(r.book?.available_quantity > 0)} onClick={() => lend(r)}>
                    Cho mượn
                  </button>
                  <button type="button" className="btn-outline" disabled={busyId === r.id} onClick={() => remove(r)}>
                    Huỷ lượt
                  </button>
                </div>
              )}
            </td>
          </tr>
        ))}
      </DataTable>
    </div>
  );
}
