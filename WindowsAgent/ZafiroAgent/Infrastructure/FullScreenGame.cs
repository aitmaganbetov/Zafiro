using System;
using System.Runtime.InteropServices;

namespace ZafiroAgent.Infrastructure
{
    /// <summary>
    /// Игра в эксклюзивном полноэкранном режиме («На весь экран» в настройках игры): поверх неё
    /// Windows не показывает окна, а появившееся окно может свернуть игру. Определяется так же,
    /// как Windows решает, показывать ли свои уведомления.
    /// </summary>
    public static class FullScreenGame
    {
        // QUNS_RUNNING_D3D_FULL_SCREEN. Полноэкранные окна без эксклюзивного режима (окно без рамки,
        // сама оболочка агента) дают другое состояние — там уведомления видны.
        private const int RunningD3DFullScreen = 3;

        [DllImport("shell32.dll")]
        private static extern int SHQueryUserNotificationState(out int state);

        public static bool Running()
        {
            try
            {
                return SHQueryUserNotificationState(out var state) == 0 && state == RunningD3DFullScreen;
            }
            catch (Exception ex)
            {
                Services.SafeLog.Write("[FullScreen] state unavailable: " + ex.GetType().Name);
                return false;
            }
        }
    }
}
