import { useState } from 'react'
import { NavLink, Outlet, useNavigate, useLocation } from 'react-router-dom'
import { FaChevronRight } from 'react-icons/fa'
import { ROLES, canAccess, clearIdentity, hasRole, isSuperAdmin } from '../../features/auth/auth'
import { adminPortalNav } from '../../features/auth/adminPortalNav'
import { roomMapNav } from '../../features/timetable/roomMapNav'
import DashboardHeader from './DashboardHeader'
import DashboardFooter from './DashboardFooter'

/**
 * nav prop shape:
 * [
 *   { label: 'القائمة الرئيسية', items: [{ to, Icon, ar, en }] },
 *   { label: 'أخرى',            items: [{ to, Icon, ar, en }] },
 * ]
 */
export default function DashboardLayout({ nav = [], appTitle = 'جامعة الرواد', Navigation, portalClassName = '' }) {
  const [collapsed, setCollapsed]   = useState(false)
  const [mobileOpen, setMobileOpen] = useState(false)
  const navigate  = useNavigate()
  const location  = useLocation()
  const user      = JSON.parse(localStorage.getItem('user') || '{}')

  // Auto-derive page title from nav items based on current URL
  // Every signed-in account gets the room map; ministry accounts are confined to their own portal.
  const shared = hasRole(ROLES.ministryObserver, user) ? nav : [...nav, roomMapNav]
  const authorizedNav = (isSuperAdmin(user) ? [...shared, adminPortalNav] : shared)
    .map(section => ({ ...section, items: section.items.filter(item => canAccess(item)) }))
    .filter(section => section.items.length > 0)
  const allItems   = authorizedNav.flatMap(s => s.items)
  const activeItem = allItems.find(item => location.pathname === item.to)
    // Longest matching prefix, so a detail page is titled after its own section, not the portal home.
    ?? allItems.filter(item => location.pathname.startsWith(item.to + '/')).sort((a, b) => b.to.length - a.to.length)[0]
  const pageTitle  = activeItem?.ar || appTitle

  const logout = () => {
    clearIdentity()
    navigate('/login')
  }

  const sidebarWidth    = collapsed ? 'w-[76px]'              : 'w-[272px]'
  const mobileTranslate = mobileOpen ? 'max-[820px]:translate-x-0' : 'max-[820px]:translate-x-full'

  const renderSection = (section, idx) => (
    <div key={idx} className="flex flex-col gap-0.5 pb-0.5">
      {!collapsed && (
        <span className="text-[9px] font-bold uppercase tracking-[1.2px] text-white/25 px-3.5 pt-2.5 pb-1 block" dir="rtl">
          {section.label}
        </span>
      )}
      {section.items.map(({ to, Icon, ar, en, end }) => (
        <NavLink
          key={to}
          to={to}
          end={end ?? false}
          title={collapsed ? ar : undefined}
          className={({ isActive }) => [
            'flex items-center gap-3 px-3.5 py-[11px] rounded-[10px] no-underline overflow-hidden whitespace-nowrap relative transition-all duration-200 border-r-[3px]',
            isActive
              ? 'border-r-primary-light text-white shadow-[inset_0_0_24px_rgba(86,153,51,0.1),0_2px_10px_rgba(86,153,51,0.1)]'
              : 'border-r-transparent text-white/86 hover:bg-primary/12 hover:text-white hover:-translate-x-[3px]',
          ].join(' ')}
          style={({ isActive }) => ({
            direction: 'rtl',
            background: isActive
              ? 'linear-gradient(to left, rgba(86,153,51,0.32) 0%, rgba(86,153,51,0.08) 100%)'
              : undefined,
          })}
        >
          {({ isActive }) => (
            <>
              <Icon className={`text-[16px] flex-shrink-0 w-[18px] text-center transition-all duration-200 ${isActive ? 'text-primary-light [filter:drop-shadow(0_0_6px_rgba(122,179,86,0.7))]' : ''}`} />
              {!collapsed && (
                <span className="flex flex-col gap-px flex-1 min-w-0 overflow-hidden">
                  <span className={`text-[13.5px] ${isActive ? 'font-bold' : 'font-semibold'}`}>{ar}</span>
                  <span className={`text-[9.5px] tracking-[0.2px] ${isActive ? 'text-white/48' : 'text-white/40'}`}>{en}</span>
                </span>
              )}
              <span
                className={`block w-1.5 h-1.5 rounded-full flex-shrink-0 transition-opacity duration-200 bg-primary-light ${isActive ? 'opacity-100 shadow-[0_0_8px_rgba(122,179,86,0.9)] animate-[dotPulse_2s_ease-in-out_infinite]' : 'opacity-0'}`}
                aria-hidden
              />
            </>
          )}
        </NavLink>
      ))}
    </div>
  )

  return (
    <div className={`flex min-h-screen bg-[#f0f5ec] ${portalClassName}`} dir="rtl">

      {/* Mobile overlay */}
        {mobileOpen && (
        <div
          className="fixed inset-0 bg-black/52 z-40 backdrop-blur-[4px] print:hidden"
          onClick={() => setMobileOpen(false)}
        />
      )}

      {/* ── Sidebar ── */}
      <aside
        className={[
          'h-screen sticky top-0 flex-shrink-0 flex flex-col overflow-hidden z-50 print:hidden',
          'transition-[width] duration-300 ease-[cubic-bezier(0.4,0,0.2,1)]',
          sidebarWidth,
          'max-[820px]:fixed max-[820px]:right-0 max-[820px]:top-0 max-[820px]:w-[272px] max-[820px]:transition-transform',
          mobileTranslate,
        ].join(' ')}
        style={{ background: 'linear-gradient(175deg, #243d16 0%, #1a2e10 48%, #0f2007 100%)' }}
      >
        <div className="absolute inset-0 pointer-events-none z-0" style={{ backgroundImage: 'radial-gradient(circle, rgba(86,153,51,0.1) 1px, transparent 1px)', backgroundSize: '22px 22px' }} />

        <div className="relative z-[1] flex flex-col h-full">

          {/* Top accent bar */}
          <div className="h-1 flex-shrink-0 animate-[barFlow_3.5s_linear_infinite]" style={{ background: 'linear-gradient(90deg, #417327, #7ab356, #a8d68a, #7ab356, #417327)', backgroundSize: '200% 100%' }} />

          {/* Logo */}
          <div className="flex items-center gap-3 px-4 py-[18px] min-h-[82px] border-b border-white/6 overflow-hidden" dir="rtl">
            <div className="flex-shrink-0 w-[46px] h-[46px] rounded-full p-[2px] animate-[ringRotate_6s_linear_infinite] shadow-[0_0_18px_rgba(86,153,51,0.45)]" style={{ background: 'conic-gradient(from 0deg, #569933, #7ab356, #a8d68a, #569933)' }}>
              <img src="/logo.png" alt="Logo" className="w-full h-full rounded-full object-contain bg-white p-1 block" />
            </div>
            {!collapsed && (
              <div className="flex flex-col min-w-0 overflow-hidden">
                <span className="text-[12.5px] font-black text-white whitespace-nowrap overflow-hidden text-ellipsis tracking-[0.3px]">{appTitle}</span>
                <span className="text-[9.5px] font-normal text-white/40 whitespace-nowrap overflow-hidden text-ellipsis mt-[3px] tracking-[0.4px]">Alrowad University</span>
              </div>
            )}
          </div>

          {/* Collapse toggle */}
          <button
            className="flex items-center justify-center my-[7px] mx-auto w-8 h-8 border border-white/9 rounded-[9px] bg-white/4 text-white/40 cursor-pointer transition-all duration-[220ms] flex-shrink-0 hover:bg-primary/20 hover:border-primary/38 hover:text-white"
            onClick={() => setCollapsed(v => !v)}
            title={collapsed ? 'توسيع القائمة' : 'طي القائمة'}
          >
            <FaChevronRight className={`text-[13px] transition-transform duration-300 ${!collapsed ? 'rotate-180' : ''}`} />
          </button>

          {/* Nav */}
          <nav
            className="flex-1 px-[10px] pt-2 flex flex-col gap-2 overflow-y-auto overflow-x-hidden [&::-webkit-scrollbar]:w-[3px] [&::-webkit-scrollbar-thumb]:bg-white/7 [&::-webkit-scrollbar-thumb]:rounded-[3px]"
            dir="rtl"
          >
            {Navigation ? <Navigation sections={authorizedNav} collapsed={collapsed} expandSidebar={() => setCollapsed(false)} onNavigate={() => setMobileOpen(false)} renderSection={renderSection} /> : authorizedNav.map((section, idx) => (
              <>
                {idx > 0 && <div key={`divider-${idx}`} className="h-px bg-white/6 mx-3" />}
                {renderSection(section, idx)}
              </>
            ))}
          </nav>

          {/* Bottom fade */}
          <div className="h-7 flex-shrink-0 pointer-events-none" style={{ background: 'linear-gradient(to top, #0f2007 0%, transparent 100%)' }} />

          {/* The account menu lives in the header to avoid duplicated user controls. */}
          <div className="px-4 py-3 border-t border-white/6 text-center" dir="rtl">
            {!collapsed && <span className="text-[11.5px] text-white/35">النظام الإداري والأكاديمي</span>}
          </div>

        </div>
      </aside>

      {/* ── Main area ── */}
      <div className="flex-1 min-w-0 flex flex-col" dir="ltr">

        <DashboardHeader appTitle={appTitle} pageTitle={pageTitle} activeItem={activeItem} user={user} toggleMenu={() => setMobileOpen(v => !v)} logout={logout} />

        {/* ← Page content goes here via Outlet */}
        <main className="flex-1 px-8 pt-7 pb-12 min-w-0 max-[820px]:px-4 max-[820px]:pt-5" dir="rtl">
          <Outlet />
        </main>

        <DashboardFooter />
      </div>
    </div>
  )
}
