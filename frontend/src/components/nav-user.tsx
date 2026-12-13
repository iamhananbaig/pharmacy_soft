import { useState } from 'react';
import { useTheme } from '@/contexts/ThemeContext';
import { ChangePasswordDialog } from '@/components/ChangePasswordDialog';
import { AppDownloadDialog } from '@/components/AppDownloadDialog';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  useSidebar,
} from '@/components/ui/sidebar';
import { Sun, Moon, SignOut, CaretUpDown, Key, DeviceMobile } from '@phosphor-icons/react';

interface NavUserProps {
  user: {
    name: string;
    email: string;
  };
  onLogout: () => void;
}

export function NavUser({ user, onLogout }: NavUserProps) {
  const { isMobile } = useSidebar();
  const { theme, toggleTheme } = useTheme();
  const [passwordOpen, setPasswordOpen] = useState(false);
  const [appOpen, setAppOpen] = useState(false);

  const initials = user.name
    .split(' ')
    .map((n) => n[0])
    .join('')
    .toUpperCase()
    .slice(0, 2);

  return (
    <SidebarMenu>
      <SidebarMenuItem>
        <DropdownMenu>
          <DropdownMenuTrigger
            render={
              <SidebarMenuButton
                size="lg"
                className="data-[state=open]:bg-sidebar-accent data-[state=open]:text-sidebar-accent-foreground"
              />
            }
          >
            <Avatar className="size-8 rounded-lg">
              <AvatarFallback className="rounded-lg">{initials}</AvatarFallback>
            </Avatar>
            <div className="grid flex-1 text-left text-sm leading-tight">
              <span className="truncate font-medium">{user.name}</span>
              <span className="truncate text-xs text-muted-foreground">{user.email}</span>
            </div>
            <CaretUpDown className="ml-auto size-4" />
          </DropdownMenuTrigger>
          <DropdownMenuContent
            className="w-56 rounded-lg"
            side={isMobile ? 'bottom' : 'right'}
            align="end"
            sideOffset={4}
          >
            <DropdownMenuGroup>
              <DropdownMenuItem onClick={toggleTheme}>
                {theme === 'light' ? <Moon className="size-4" /> : <Sun className="size-4" />}
                <span>{theme === 'light' ? 'Dark mode' : 'Light mode'}</span>
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => setPasswordOpen(true)}>
                <Key className="size-4" />
                <span>Change password</span>
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => setAppOpen(true)}>
                <DeviceMobile className="size-4" />
                <span>Get the phone app</span>
              </DropdownMenuItem>
            </DropdownMenuGroup>
            <DropdownMenuItem onClick={onLogout}>
              <SignOut className="size-4" />
              <span>Log out</span>
            </DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
        <ChangePasswordDialog open={passwordOpen} onOpenChange={setPasswordOpen} />
        <AppDownloadDialog open={appOpen} onOpenChange={setAppOpen} />
      </SidebarMenuItem>
    </SidebarMenu>
  );
}
