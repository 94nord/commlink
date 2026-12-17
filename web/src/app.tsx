import { AuthProvider } from '@/auth/AuthContext';
import { RequireAdmin, RequireAuth, RequireModule } from '@/auth/RequireAuth';
import ForgotPassword from '@/pages/auth/forgot-password';
import Login from '@/pages/auth/login';
import ResetPassword from '@/pages/auth/reset-password';
import BookingPage from '@/pages/booking/page';
import BroadcastsIndex from '@/pages/broadcasts/index';
import BroadcastsNew from '@/pages/broadcasts/new';
import BroadcastsShow from '@/pages/broadcasts/show';
import CasesIndex from '@/pages/cases/index';
import CasesShow from '@/pages/cases/show';
import CorporationEdit from '@/pages/corporation/edit';
import CustomersIndex from '@/pages/customers/index';
import CustomersShow from '@/pages/customers/show';
import InboxIndex from '@/pages/inbox/index';
import InvitationForm from '@/pages/invitations/form';
import InvitationsIndex from '@/pages/invitations/index';
import InvitationShow from '@/pages/invitations/show';
import Appearance from '@/pages/settings/appearance';
import LanguageSettings from '@/pages/settings/language';
import PasswordSettings from '@/pages/settings/password';
import StaffIndex from '@/pages/staff/index';
import TagsIndex from '@/pages/tags/index';
import UploadPhotos from '@/pages/uploads/photos';
import { Navigate, Route, Routes } from 'react-router-dom';

export function App() {
    return (
        <AuthProvider>
            <Routes>
                <Route path="/login" element={<Login />} />
                <Route path="/forgot-password" element={<ForgotPassword />} />
                <Route path="/reset-password/:token" element={<ResetPassword />} />
                {/* The customer's photo upload page. No account behind it —
                    the token in the URL is the whole authority. */}
                <Route path="/u/:token" element={<UploadPhotos />} />
                {/* A recipient's booking page, behind their invitation link
                    — the same kind of door as the upload page. */}
                <Route path="/b/:token" element={<BookingPage />} />

                <Route element={<RequireAuth />}>
                    <Route path="/" element={<Navigate to="/inbox" replace />} />
                    <Route path="/inbox" element={<InboxIndex />} />
                    {/* A conversation being drafted, before its first message exists. */}
                    <Route path="/inbox/new" element={<InboxIndex />} />
                    <Route path="/inbox/broadcasts" element={<BroadcastsIndex />} />
                    <Route path="/inbox/broadcasts/new" element={<BroadcastsNew />} />
                    <Route path="/inbox/broadcasts/:id" element={<BroadcastsShow />} />
                    <Route path="/inbox/:id" element={<InboxIndex />} />
                    {/* The dashboard is gone; old links land in the inbox. */}
                    <Route path="/dashboard" element={<Navigate to="/inbox" replace />} />
                    <Route element={<RequireModule module="invitations" />}>
                        <Route path="/invitations" element={<InvitationsIndex />} />
                        <Route path="/invitations/new" element={<InvitationForm />} />
                        <Route path="/invitations/:id/edit" element={<InvitationForm />} />
                        <Route path="/invitations/:id" element={<InvitationShow />} />
                    </Route>
                    <Route path="/cases" element={<CasesIndex />} />
                    <Route path="/cases/:id" element={<CasesShow />} />
                    <Route path="/customers" element={<CustomersIndex />} />
                    <Route path="/customers/:id" element={<CustomersShow />} />
                    {/* Name/email are admin-managed from the Staff list now,
                        and self-service account deletion is gone — nothing
                        legitimate was ever on a Profile settings page beyond
                        those two, so Settings starts on Password instead. */}
                    <Route path="/settings" element={<Navigate to="/settings/password" replace />} />
                    <Route path="/settings/password" element={<PasswordSettings />} />
                    <Route path="/settings/appearance" element={<Appearance />} />
                    <Route path="/settings/language" element={<LanguageSettings />} />

                    <Route element={<RequireAdmin />}>
                        <Route path="/staff" element={<StaffIndex />} />
                        <Route path="/corporation" element={<CorporationEdit />} />
                        <Route path="/corporation/tags" element={<TagsIndex />} />
                    </Route>
                </Route>
            </Routes>
        </AuthProvider>
    );
}
