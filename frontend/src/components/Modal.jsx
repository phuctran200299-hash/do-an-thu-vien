import { useEffect, useRef } from "react";
import { createPortal } from "react-dom";
import { AnimatePresence, motion } from "framer-motion";
import { X } from "lucide-react";

/** Khung modal dùng chung: canh giữa, tiêu đề và nút thao tác cố định, phần nội dung tự cuộn. */
export default function Modal({ open, onClose, title, subtitle, footer, onSubmit, size = "max-w-lg", children }) {
  const closeRef = useRef(onClose);
  useEffect(() => {
    closeRef.current = onClose;
  });

  useEffect(() => {
    if (!open) return;
    const onKey = (e) => e.key === "Escape" && closeRef.current();
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open]);

  return createPortal(
    <AnimatePresence>
      {open && (
        <motion.div
          data-overlay
          className="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50 p-3 sm:p-6"
          initial={{ opacity: 0 }}
          animate={{ opacity: 1 }}
          exit={{ opacity: 0 }}
          transition={{ duration: 0.18 }}
          // chỉ đóng khi nhấn đúng vào nền, không đóng khi đang bôi đen chữ rồi thả chuột ra ngoài
          onMouseDown={(e) => e.target === e.currentTarget && onClose()}
        >
          <motion.form
            role="dialog"
            aria-modal="true"
            aria-label={title}
            onSubmit={onSubmit}
            className={`flex max-h-full w-full ${size} flex-col overflow-hidden rounded-2xl bg-white shadow-2xl`}
            initial={{ y: 12, scale: 0.98 }}
            animate={{ y: 0, scale: 1 }}
            exit={{ y: 12, scale: 0.98 }}
            transition={{ duration: 0.2, ease: "easeOut" }}
          >
            <header className="flex items-start justify-between gap-4 border-b border-gray-100 px-6 py-4">
              <div>
                <h2 className="text-lg font-bold text-gray-900">{title}</h2>
                {subtitle && <p className="mt-0.5 text-xs text-gray-500">{subtitle}</p>}
              </div>
              <button type="button" onClick={onClose} aria-label="Đóng" className="-mr-2 rounded-lg p-2 text-gray-400 transition hover:bg-gray-100 hover:text-gray-700">
                <X size={18} />
              </button>
            </header>
            <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-6 py-5">{children}</div>
            {footer && <footer className="flex justify-end gap-2 border-t border-gray-100 bg-gray-50 px-6 py-3">{footer}</footer>}
          </motion.form>
        </motion.div>
      )}
    </AnimatePresence>,
    document.body
  );
}
