using System;
using System.Media;

namespace ZafiroAgent.Infrastructure
{
    /// <summary>
    /// Уведомления клиенту — только звуком Windows, без окна поверх игры: время сессии, её конец,
    /// ответ в чате и сообщение с карты клуба.
    /// </summary>
    public static class NoticeSound
    {
        public enum Kind { SessionTime, SessionOver, Chat, StaffMessage }

        public static void Play(Kind kind)
        {
            try
            {
                (kind switch
                {
                    Kind.SessionOver => SystemSounds.Hand,
                    Kind.SessionTime => SystemSounds.Exclamation,
                    _ => SystemSounds.Asterisk
                }).Play();
            }
            catch (Exception ex)
            {
                Services.SafeLog.Write("[Notice] sound failed: " + ex.GetType().Name);
            }
        }
    }
}
