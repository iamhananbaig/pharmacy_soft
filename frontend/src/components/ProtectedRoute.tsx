import { type ReactNode } from 'react';
import { Navigate } from 'react-router';
import { useAuth } from '@/contexts/AuthContext';
import { PageSpinner } from '@/components/PageSpinner';

export function ProtectedRoute({ children }: { children: ReactNode }) {
  const { user, loading } = useAuth();
  if (loading) return <div className="min-h-screen"><PageSpinner /></div>;
  if (!user) return <Navigate to="/login" replace />;
  return <>{children}</>;
}
