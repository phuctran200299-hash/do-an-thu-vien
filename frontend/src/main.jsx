import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter } from 'react-router-dom'
import { MotionConfig } from 'framer-motion'
import './index.css'
import App from './App.jsx'
import { AuthProvider } from './context/AuthContext.jsx'
import { DialogProvider } from './context/DialogContext.jsx'

createRoot(document.getElementById('root')).render(
  <StrictMode>
    <BrowserRouter>
      <AuthProvider>
        {/* tắt hiệu ứng chuyển động khi hệ điều hành bật chế độ giảm chuyển động */}
        <MotionConfig reducedMotion="user">
          <DialogProvider>
            <App />
          </DialogProvider>
        </MotionConfig>
      </AuthProvider>
    </BrowserRouter>
  </StrictMode>,
)
