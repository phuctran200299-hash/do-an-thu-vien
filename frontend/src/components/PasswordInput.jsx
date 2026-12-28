import { useState } from "react";
import { Eye, EyeOff } from "lucide-react";

/** Ô mật khẩu có nút con mắt để ẩn/hiện nội dung đang nhập. */
export default function PasswordInput({ className = "input", ...props }) {
  const [visible, setVisible] = useState(false);
  const label = visible ? "Ẩn mật khẩu" : "Hiện mật khẩu";

  return (
    <div className="relative">
      <input {...props} type={visible ? "text" : "password"} className={`${className} !pr-11`} />
      <button
        type="button"
        onClick={() => setVisible((v) => !v)}
        className="absolute inset-y-0 right-0 flex items-center px-3 text-gray-400 hover:text-gray-700"
        aria-label={label}
        title={label}
      >
        {visible ? <EyeOff size={18} /> : <Eye size={18} />}
      </button>
    </div>
  );
}
