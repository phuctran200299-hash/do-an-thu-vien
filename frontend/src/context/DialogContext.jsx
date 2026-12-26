import { createContext, useCallback, useContext, useEffect, useRef, useState } from "react";
import { AlertCircle, CheckCircle2, HelpCircle, Info } from "lucide-react";

// Hộp thoại thông báo / xác nhận dùng chung toàn ứng dụng (thay cho window.alert, window.confirm
// và các dải thông báo nằm trong trang). Dùng thẻ <dialog> gốc mở bằng showModal(): trình duyệt tự
// lo vùng nền bị vô hiệu, giữ tiêu điểm bàn phím, phím Esc và trả tiêu điểm về nút đã mở hộp thoại.

const DialogContext = createContext(null);

const TONES = {
  success: { title: "Thành công", Icon: CheckCircle2, icon: "bg-emerald-100 text-emerald-600" },
  error: { title: "Có lỗi xảy ra", Icon: AlertCircle, icon: "bg-rose-100 text-rose-600" },
  info: { title: "Thông báo", Icon: Info, icon: "bg-primary-100 text-primary-600" },
  confirm: { title: "Xác nhận", Icon: HelpCircle, icon: "bg-amber-100 text-amber-600" },
};

export function DialogProvider({ children }) {
  const dialogRef = useRef(null);
  const resolveRef = useRef(null);
  const currentRef = useRef(null); // { key, promise } của hộp thoại đang mở
  const [config, setConfig] = useState(null);

  const open = useCallback((cfg) => {
    const key = JSON.stringify(cfg);
    // gọi lại đúng nội dung đang hiển thị thì dùng lại hộp thoại đó
    if (currentRef.current?.key === key) return currentRef.current.promise;
    resolveRef.current?.(false);
    const promise = new Promise((resolve) => {
      resolveRef.current = resolve;
    });
    currentRef.current = { key, promise };
    setConfig(cfg);
    return promise;
  }, []);

  const notify = useCallback((message, tone = "info") => open({ kind: "notice", tone, message }), [open]);

  const confirm = useCallback(
    (message, { title = "Xác nhận", confirmLabel = "Đồng ý", danger = false } = {}) =>
      open({ kind: "confirm", tone: "confirm", message, title, confirmLabel, danger }),
    [open]
  );

  useEffect(() => {
    const dialog = dialogRef.current;
    if (!config || !dialog) return;
    if (!dialog.open) dialog.showModal();
    // với hộp xác nhận, tiêu điểm đặt ở nút an toàn (Huỷ); với thông báo thì ở nút Đóng
    dialog.querySelector("[data-autofocus]")?.focus();
  }, [config]);

  const handleClose = () => {
    const dialog = dialogRef.current;
    const accepted = dialog.returnValue === "ok";
    dialog.returnValue = ""; // Esc không đặt giá trị nên phải xoá giá trị cũ, tránh lần sau hiểu nhầm
    resolveRef.current?.(accepted);
    resolveRef.current = null;
    currentRef.current = null;
    setConfig(null);
  };

  const tone = config ? TONES[config.tone] || TONES.info : TONES.info;
  const title = config?.kind === "confirm" ? config.title : tone.title;
  const isConfirm = config?.kind === "confirm";

  return (
    <DialogContext.Provider value={{ notify, confirm }}>
      {children}
      <dialog
        ref={dialogRef}
        onClose={handleClose}
        aria-labelledby="app-dialog-title"
        aria-describedby="app-dialog-message"
        className="app-dialog m-auto w-[min(26rem,calc(100vw-2rem))] rounded-2xl border-0 bg-white p-0 text-gray-800 shadow-2xl backdrop:bg-gray-900/50 backdrop:backdrop-blur-sm"
      >
        {config && (
          <form method="dialog" className="p-6">
            <div className="flex items-start gap-4">
              <span className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-full ${tone.icon}`}>
                <tone.Icon size={22} />
              </span>
              <div className="min-w-0 flex-1">
                <h1 id="app-dialog-title" className="text-base font-bold text-gray-900">
                  {title}
                </h1>
                <p id="app-dialog-message" className="mt-1 whitespace-pre-line break-words text-sm text-gray-600">
                  {config.message}
                </p>
              </div>
            </div>

            <div className="mt-6 flex justify-end gap-2">
              {isConfirm ? (
                <>
                  <button type="submit" value="cancel" data-autofocus className="btn-secondary">
                    Huỷ
                  </button>
                  <button
                    type="submit"
                    value="ok"
                    className={config.danger ? "btn-danger" : "btn-primary"}
                  >
                    {config.confirmLabel}
                  </button>
                </>
              ) : (
                <button type="submit" value="ok" data-autofocus className="btn-primary">
                  Đóng
                </button>
              )}
            </div>
          </form>
        )}
      </dialog>
    </DialogContext.Provider>
  );
}

// eslint-disable-next-line react-refresh/only-export-components
export function useDialog() {
  const ctx = useContext(DialogContext);
  if (!ctx) throw new Error("useDialog phải được dùng bên trong <DialogProvider>");
  return ctx;
}
